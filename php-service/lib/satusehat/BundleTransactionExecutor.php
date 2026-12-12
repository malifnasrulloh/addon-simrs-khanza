<?php

declare(strict_types=1);

/**
 * BundleTransactionExecutor — executes Jalur A `Bundle (type: transaction)`
 * submissions, persists returned IHS IDs + canonical hashes, isolates failing
 * entries on 400/422 without stalling valid siblings, and guards 5xx/timeouts
 * against Rule 20002 duplicate creation.
 */
final class BundleTransactionExecutor
{
    private SatuSehatClient $api;
    private \PDO $mysql;
    private OrchestratorStateStore $stateStore;
    private Logger $log;
    private string $orgId;

    public function __construct(
        SatuSehatClient $api,
        \PDO $mysql,
        OrchestratorStateStore $stateStore,
        Logger $log,
        string $orgId
    ) {
        $this->api = $api;
        $this->mysql = $mysql;
        $this->stateStore = $stateStore;
        $this->log = $log;
        $this->orgId = $orgId;
    }

    /**
     * Execute a built visit Bundle transaction.
     *
     * @return array{status:string, sent:int, isolated:int, network_unknown:bool}
     */
    public function execute(string $noRawat, array $builtVisit, bool $dryRun = false): array
    {
        $bundle = $builtVisit['bundle'] ?? [];
        $entries = $bundle['entry'] ?? [];
        $metas = $builtVisit['entry_metas'] ?? [];

        if (empty($entries)) {
            return ['status' => 'empty', 'sent' => 0, 'isolated' => 0, 'network_unknown' => false];
        }

        if ($dryRun) {
            return ['status' => 'dry_run', 'sent' => 0, 'isolated' => 0, 'network_unknown' => false];
        }

        // If a previous run left this visit in NETWORK_UNKNOWN, reconcile Encounter ID first
        if ($this->stateStore->getVisitStatus($noRawat) === 'NETWORK_UNKNOWN') {
            $recovered = $this->reconcileNetworkUnknown($noRawat);
            if (!empty($recovered['Encounter'])) {
                [$entries, $metas] = $this->pruneRecoveredParent($entries, $metas, 'Encounter', $recovered['Encounter']);
                $bundle['entry'] = $entries;
                if (empty($entries)) {
                    $this->stateStore->markVisitStatus($noRawat, 'DONE', null);
                    return ['status' => 'success', 'sent' => 0, 'isolated' => 0, 'network_unknown' => false];
                }
            }
        }

        $res = $this->api->postBundle($bundle);
        $code = (int) ($res['code'] ?? 0);

        // Uncertain outcome (timeout / 5xx) — NEVER blind-retry POST (Rule 20002)
        if ($code === 0 || $code >= 500) {
            $msg = (string) ($res['message'] ?? "HTTP {$code}");
            $this->stateStore->markVisitStatus($noRawat, 'NETWORK_UNKNOWN', $msg);
            $this->log->warning("[TX-BUNDLE] {$noRawat}: Uncertain outcome (HTTP {$code}) — marked NETWORK_UNKNOWN (no blind retry).");
            return ['status' => 'network_unknown', 'sent' => 0, 'isolated' => 0, 'network_unknown' => true];
        }

        // HTTP 2xx transaction-response
        if (!empty($res['success']) && isset($res['data']['entry']) && is_array($res['data']['entry'])) {
            $sentCount = $this->persistTransactionResponse($entries, $metas, $res['data']['entry']);
            $status = empty($builtVisit['held']) ? 'DONE' : 'PARTIAL_ERROR';
            $this->stateStore->markVisitStatus($noRawat, $status, null);
            return [
                'status'          => empty($builtVisit['held']) ? 'success' : 'partial',
                'sent'            => $sentCount,
                'isolated'        => 0,
                'network_unknown' => false,
            ];
        }

        // HTTP 400/422: attempt OperationOutcome isolation + 1 clean retry
        if (in_array($code, [400, 422], true)) {
            $badIndices = self::extractFailingIndices($res['data'] ?? []);
            if ($badIndices !== []) {
                $isolatedCount = 0;
                $badFullUrls = [];
                foreach ($badIndices as $idx) {
                    if (isset($metas[$idx], $entries[$idx])) {
                        $m = $metas[$idx];
                        $errState = $this->classifyFailureState($res);
                        $errMsg = SatuSehatClient::extractErrorMsg($res);
                        $this->stateStore->markEntryFailure($m['resource_type'], $m['local_key'], $errState, $errMsg);
                        $badFullUrls[$entries[$idx]['fullUrl']] = true;
                        $isolatedCount++;
                    }
                }

                // Prune isolated entries + any children referencing their urn:uuid
                [$cleanEntries, $cleanMetas] = $this->pruneBadEntries($entries, $metas, $badFullUrls);
                if (!empty($cleanEntries)) {
                    $retryBundle = $bundle;
                    $retryBundle['entry'] = $cleanEntries;
                    $retryRes = $this->api->postBundle($retryBundle);
                    $retryCode = (int) ($retryRes['code'] ?? 0);

                    if ($retryCode === 0 || $retryCode >= 500) {
                        $this->stateStore->markVisitStatus($noRawat, 'NETWORK_UNKNOWN', "Clean retry HTTP {$retryCode}");
                        return ['status' => 'network_unknown', 'sent' => 0, 'isolated' => $isolatedCount, 'network_unknown' => true];
                    }

                    if (!empty($retryRes['success']) && isset($retryRes['data']['entry'])) {
                        $sentCount = $this->persistTransactionResponse($cleanEntries, $cleanMetas, $retryRes['data']['entry']);
                        $this->stateStore->markVisitStatus($noRawat, 'PARTIAL_ERROR', "Isolated {$isolatedCount} entry");
                        return [
                            'status'          => 'partial',
                            'sent'            => $sentCount,
                            'isolated'        => $isolatedCount,
                            'network_unknown' => false,
                        ];
                    }
                }
            }

            // Fallback: sequential per-resource POST so healthy Encounter & siblings still enter
            return $this->fallbackPerResource($noRawat, $entries, $metas);
        }

        // Other non-retryable failure (e.g. 401/403)
        $this->stateStore->markVisitStatus($noRawat, 'PARTIAL_ERROR', "HTTP {$code}");
        return ['status' => 'failed', 'sent' => 0, 'isolated' => 0, 'network_unknown' => false];
    }

    /**
     * Recover already-created Encounter ID on SATUSEHAT via identifier GET lookup.
     *
     * @return array<string,string> recovered resourceType => satusehatId
     */
    public function reconcileNetworkUnknown(string $noRawat): array
    {
        $recovered = [];
        $identifier = urlencode("http://sys-ids.kemkes.go.id/encounter/{$this->orgId}|{$noRawat}");
        $res = $this->api->get("/Encounter?identifier={$identifier}");
        if (!empty($res['success']) && !empty($res['data']['entry'][0]['resource']['id'])) {
            $encId = (string) $res['data']['entry'][0]['resource']['id'];
            $this->persistId([
                'table'  => 'satu_sehat_encounter',
                'id_col' => 'id_encounter',
                'keys'   => ['no_rawat' => $noRawat],
            ], $encId);
            $recovered['Encounter'] = $encId;
            $this->stateStore->markVisitStatus($noRawat, 'PARTIAL_ERROR', "Recovered Encounter {$encId}");
            $this->log->info("[RECONCILE] {$noRawat}: Recovered Encounter/{$encId} via identifier lookup.");
        }
        return $recovered;
    }

    private function fallbackPerResource(string $noRawat, array $entries, array $metas): array
    {
        $sent = 0;
        $isolated = 0;
        $resolvedByUuid = [];
        $networkUnknown = false;

        foreach ($entries as $i => $entry) {
            $meta = $metas[$i] ?? null;
            $payload = $entry['resource'] ?? null;
            $fullUrl = (string) ($entry['fullUrl'] ?? '');
            if ($meta === null || !is_array($payload)) {
                continue;
            }

            // Rewrite any urn:uuid referencing already-sent parents in this fallback loop
            $unresolvedDep = false;
            $payload = self::rewriteUuidMap($payload, $resolvedByUuid, $unresolvedDep);
            if ($unresolvedDep) {
                $isolated++;
                continue;
            }

            $fhirType = (string) ($meta['fhir_type'] ?? ($payload['resourceType'] ?? ''));
            $res = $this->api->post('/' . $fhirType, $payload);
            $code = (int) ($res['code'] ?? 0);

            if ($code === 0 || $code >= 500) {
                $this->stateStore->markVisitStatus($noRawat, 'NETWORK_UNKNOWN', "Fallback {$fhirType} HTTP {$code}");
                $networkUnknown = true;
                break;
            }

            if (!empty($res['success']) && !empty($res['data']['id'])) {
                $newId = (string) $res['data']['id'];
                if ($fullUrl !== '') {
                    $resolvedByUuid[$fullUrl] = "{$fhirType}/{$newId}";
                }
                if (!empty($meta['persist_keys'])) {
                    $this->persistId($meta['persist_keys'], $newId);
                }
                if (!empty($meta['canonical_hash'])) {
                    $this->stateStore->savePayloadHash($meta['resource_type'], $meta['local_key'], $meta['canonical_hash'], 'synced');
                }
                $sent++;
            } else {
                $state = $this->classifyFailureState($res);
                if ($state === 'duplicate_remote') {
                    $recoveredId = $this->tryRecoverDuplicateByIdentifier($fhirType, $payload);
                    if ($recoveredId !== null) {
                        if ($fullUrl !== '') {
                            $resolvedByUuid[$fullUrl] = "{$fhirType}/{$recoveredId}";
                        }
                        if (!empty($meta['persist_keys'])) {
                            $this->persistId($meta['persist_keys'], $recoveredId);
                        }
                        if (!empty($meta['canonical_hash'])) {
                            $this->stateStore->savePayloadHash($meta['resource_type'], $meta['local_key'], $meta['canonical_hash'], 'synced');
                        }
                        $sent++;
                        continue;
                    }
                }
                $this->stateStore->markEntryFailure($meta['resource_type'], $meta['local_key'], $state, SatuSehatClient::extractErrorMsg($res));
                $isolated++;
            }
        }

        if (!$networkUnknown) {
            $this->stateStore->markVisitStatus($noRawat, $isolated > 0 ? 'PARTIAL_ERROR' : 'DONE', null);
        }

        return [
            'status'          => $networkUnknown ? 'network_unknown' : ($sent > 0 ? ($isolated > 0 ? 'partial' : 'success') : 'failed'),
            'sent'            => $sent,
            'isolated'        => $isolated,
            'network_unknown' => $networkUnknown,
        ];
    }

    private function persistTransactionResponse(array $reqEntries, array $metas, array $respEntries): int
    {
        $byUrl = [];
        foreach ($reqEntries as $i => $req) {
            if (!empty($req['fullUrl'])) {
                $byUrl[$req['fullUrl']] = $i;
            }
        }

        $saved = 0;
        foreach ($respEntries as $ri => $resp) {
            $idx = null;
            $fullUrl = (string) ($resp['fullUrl'] ?? '');
            if ($fullUrl !== '' && isset($byUrl[$fullUrl])) {
                $idx = $byUrl[$fullUrl];
            } elseif (isset($reqEntries[$ri])) {
                $idx = $ri;
            }
            if ($idx === null || !isset($metas[$idx])) {
                continue;
            }

            $id = $resp['resource']['id']
                ?? ($resp['response']['resourceID'] ?? null)
                ?? self::extractIdFromLocation((string) ($resp['response']['location'] ?? ''));
            if (!is_string($id) || $id === '') {
                continue;
            }

            $meta = $metas[$idx];
            if (!empty($meta['persist_keys'])) {
                $this->persistId($meta['persist_keys'], $id);
            }
            if (!empty($meta['canonical_hash'])) {
                $this->stateStore->savePayloadHash($meta['resource_type'], $meta['local_key'], $meta['canonical_hash'], 'synced');
            }
            $saved++;
        }

        return $saved;
    }

    private function persistId(array $persistKeys, string $satusehatId): void
    {
        // Playbook modules without a MySQL satu_sehat_* table persist into SQLite
        if (!empty($persistKeys['sqlite_module']) && is_string($persistKeys['sqlite_module'])) {
            $sqliteKey = (string) ($persistKeys['sqlite_key'] ?? '');
            $sqliteType = (string) ($persistKeys['sqlite_type'] ?? 'Resource');
            if ($sqliteKey !== '') {
                $this->stateStore->saveModuleResourceId(
                    $persistKeys['sqlite_module'],
                    $sqliteKey,
                    $sqliteType,
                    $satusehatId
                );
            }
            if (empty($persistKeys['table'])) {
                return;
            }
        }

        $table = $persistKeys['table'] ?? '';
        $idCol = $persistKeys['id_col'] ?? '';
        $keys  = $persistKeys['keys'] ?? [];

        if (!is_string($table) || !preg_match('/^satu_sehat_[a-z0-9_]+$/', $table)
            || !is_string($idCol) || !preg_match('/^id_[a-z0-9_]+$/', $idCol)
            || !is_array($keys) || $keys === []) {
            return;
        }

        foreach ($keys as $k => $v) {
            if (!is_string($k) || !preg_match('/^[a-z0-9_]+$/', $k) || !is_scalar($v)) {
                return;
            }
        }

        $cols = array_keys($keys);
        $cols[] = $idCol;
        $colList = implode(', ', $cols);
        $phList = implode(', ', array_map(static fn($c) => ":{$c}", $cols));
        $driver = $this->mysql->getAttribute(\PDO::ATTR_DRIVER_NAME);

        $params = $keys;
        $params[$idCol] = $satusehatId;

        if ($driver === 'sqlite') {
            $conflictCols = implode(', ', array_keys($keys));
            $sql = "INSERT INTO {$table} ({$colList}) VALUES ({$phList}) "
                . "ON CONFLICT({$conflictCols}) DO UPDATE SET {$idCol} = excluded.{$idCol}";
        } else {
            $sql = "INSERT INTO {$table} ({$colList}) VALUES ({$phList}) "
                . "ON DUPLICATE KEY UPDATE {$idCol} = :_id_upd";
            $params['_id_upd'] = $satusehatId;
        }

        try {
            $stmt = $this->mysql->prepare($sql);
            $stmt->execute($params);
        } catch (\Throwable $e) {
            $this->log->warning("[PERSIST] Failed saving {$table}.{$idCol}={$satusehatId}: " . $e->getMessage());
        }
    }

    /**
     * Extract Bundle.entry[N] indices from OperationOutcome.
     *
     * @return list<int>
     */
    public static function extractFailingIndices(array $data): array
    {
        $indices = [];
        $issues = $data['issue'] ?? [];
        if (!is_array($issues)) {
            return [];
        }
        foreach ($issues as $issue) {
            $candidates = [];
            if (!empty($issue['expression']) && is_array($issue['expression'])) {
                $candidates = array_merge($candidates, $issue['expression']);
            }
            if (!empty($issue['location']) && is_array($issue['location'])) {
                $candidates = array_merge($candidates, $issue['location']);
            }
            if (!empty($issue['diagnostics']) && is_string($issue['diagnostics'])) {
                $candidates[] = $issue['diagnostics'];
            }
            if (!empty($issue['details']['text']) && is_string($issue['details']['text'])) {
                $candidates[] = $issue['details']['text'];
            }
            foreach ($candidates as $text) {
                if (is_string($text) && preg_match_all('/(?:Bundle\.)?entry\[(\d+)\]/i', $text, $m)) {
                    foreach ($m[1] as $idx) {
                        $indices[(int) $idx] = (int) $idx;
                    }
                }
            }
        }
        return array_values($indices);
    }

    private function classifyFailureState(array $res): string
    {
        $code = (int) ($res['code'] ?? 0);
        if ($code === 403) {
            return 'permission_denied';
        }
        $classified = SatuSehatClient::classifyError($res);
        return match ($classified) {
            'duplicate'                                   => 'duplicate_remote',
            'invalid_code', 'failed_rule', 'privacy_error' => $classified,
            default                                        => 'invalid_code',
        };
    }

    private function tryRecoverDuplicateByIdentifier(string $fhirType, array $payload): ?string
    {
        $idNode = $payload['identifier'] ?? null;
        if (!is_array($idNode)) {
            return null;
        }
        $first = isset($idNode['system']) ? $idNode : ($idNode[0] ?? null);
        if (!is_array($first) || empty($first['system']) || empty($first['value'])) {
            return null;
        }
        $query = urlencode($first['system'] . '|' . $first['value']);
        $res = $this->api->get("/{$fhirType}?identifier={$query}");
        if (!empty($res['success']) && !empty($res['data']['entry'][0]['resource']['id'])) {
            return (string) $res['data']['entry'][0]['resource']['id'];
        }
        return null;
    }

    private function pruneBadEntries(array $entries, array $metas, array $badFullUrls): array
    {
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($entries as $i => $entry) {
                $url = (string) ($entry['fullUrl'] ?? '');
                if (isset($badFullUrls[$url])) {
                    continue;
                }
                if (self::referencesAny($entry['resource'] ?? [], $badFullUrls)) {
                    $badFullUrls[$url] = true;
                    $changed = true;
                }
            }
        }

        $cleanEntries = [];
        $cleanMetas = [];
        foreach ($entries as $i => $entry) {
            $url = (string) ($entry['fullUrl'] ?? '');
            if (!isset($badFullUrls[$url])) {
                $cleanEntries[] = $entry;
                $cleanMetas[] = $metas[$i];
            }
        }
        return [$cleanEntries, $cleanMetas];
    }

    private function pruneRecoveredParent(array $entries, array $metas, string $parentType, string $parentId): array
    {
        $replaceMap = [];
        $keepEntries = [];
        $keepMetas = [];

        foreach ($entries as $i => $entry) {
            if (($entry['resource']['resourceType'] ?? '') === $parentType && !empty($entry['fullUrl'])) {
                $replaceMap[$entry['fullUrl']] = "{$parentType}/{$parentId}";
                continue;
            }
            $keepEntries[] = $entry;
            $keepMetas[] = $metas[$i];
        }

        if ($replaceMap !== []) {
            foreach ($keepEntries as &$entry) {
                $dummy = false;
                $entry['resource'] = self::rewriteUuidMap($entry['resource'], $replaceMap, $dummy);
            }
            unset($entry);
        }

        return [$keepEntries, $keepMetas];
    }

    private static function referencesAny(mixed $node, array $badFullUrls): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $k => $v) {
            if ($k === 'reference' && is_string($v) && isset($badFullUrls[$v])) {
                return true;
            }
            if (is_array($v) && self::referencesAny($v, $badFullUrls)) {
                return true;
            }
        }
        return false;
    }

    private static function rewriteUuidMap(mixed $node, array $resolvedByUuid, bool &$unresolvedDep): mixed
    {
        if (!is_array($node)) {
            return $node;
        }
        foreach ($node as $k => $v) {
            if ($k === 'reference' && is_string($v) && str_starts_with($v, 'urn:uuid:')) {
                if (isset($resolvedByUuid[$v])) {
                    $node[$k] = $resolvedByUuid[$v];
                } else {
                    $unresolvedDep = true;
                }
            } elseif (is_array($v)) {
                $node[$k] = self::rewriteUuidMap($v, $resolvedByUuid, $unresolvedDep);
            }
        }
        return $node;
    }

    private static function extractIdFromLocation(string $location): ?string
    {
        if ($location !== '' && preg_match('#/([0-9a-fA-F-]{8,})(?:/_history/\d+)?$#', $location, $m)) {
            return $m[1];
        }
        return null;
    }
}
