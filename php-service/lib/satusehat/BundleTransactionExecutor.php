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
    private int $txChunkSize;
    /** @var array<string,array> per-visit GET response cache for pipe-identifier duplicate recovery */
    private array $lookupCache = [];

    public function __construct(
        SatuSehatClient $api,
        \PDO $mysql,
        OrchestratorStateStore $stateStore,
        Logger $log,
        string $orgId,
        int $txChunkSize = 100
    ) {
        $this->api = $api;
        $this->mysql = $mysql;
        $this->stateStore = $stateStore;
        $this->log = $log;
        $this->orgId = $orgId;
        $this->txChunkSize = max(1, $txChunkSize);
    }

    /**
     * Execute a built visit Bundle transaction (auto-chunked to $txChunkSize entries
     * with cross-chunk urn:uuid resolution and upstream failure cascading).
     *
     * @return array{status:string, sent:int, isolated:int, network_unknown:bool}
     */
    public function execute(string $noRawat, array $builtVisit, bool $dryRun = false): array
    {
        $this->lookupCache = [];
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

        $totalEntries = count($entries);
        $resolvedByUuid = [];
        $heldFullUrls = [];
        $totalSent = 0;
        $totalIsolated = 0;

        for ($offset = 0; $offset < $totalEntries; $offset += $this->txChunkSize) {
            $chunkEntries = array_slice($entries, $offset, $this->txChunkSize);
            $chunkMetas = array_slice($metas, $offset, $this->txChunkSize);

            // Hold any entries referencing a parent failed in an earlier chunk
            if ($heldFullUrls !== []) {
                [$activeEntries, $activeMetas] = $this->pruneBadEntries($chunkEntries, $chunkMetas, $heldFullUrls);
                $droppedUrls = [];
                foreach ($activeEntries as $ae) {
                    if (!empty($ae['fullUrl'])) {
                        $droppedUrls[$ae['fullUrl']] = true;
                    }
                }
                foreach ($chunkEntries as $ci => $ce) {
                    $cu = (string) ($ce['fullUrl'] ?? '');
                    if ($cu !== '' && !isset($droppedUrls[$cu])) {
                        $heldFullUrls[$cu] = true;
                        $totalIsolated++;
                        if (isset($chunkMetas[$ci])) {
                            $cm = $chunkMetas[$ci];
                            $this->stateStore->markEntryFailure($cm['resource_type'], $cm['local_key'], 'failed_rule', 'Held: upstream dependency failed in earlier chunk');
                        }
                    }
                }
                $chunkEntries = $activeEntries;
                $chunkMetas = $activeMetas;
            }

            if ($chunkEntries === []) {
                continue;
            }

            // Rewrite urn:uuid references whose parents resolved in prior chunks
            if ($resolvedByUuid !== []) {
                foreach ($chunkEntries as &$ce) {
                    $dummy = false;
                    $ce['resource'] = self::rewriteUuidMap($ce['resource'], $resolvedByUuid, $dummy);
                }
                unset($ce);
            }

            $chunkBundle = $bundle;
            $chunkBundle['entry'] = $chunkEntries;

            $res = $this->api->postBundle($chunkBundle);
            $code = (int) ($res['code'] ?? 0);

            // Uncertain outcome (timeout / 5xx) — NEVER blind-retry POST or send further chunks
            if ($code === 0 || $code >= 500) {
                $msg = (string) ($res['message'] ?? "HTTP {$code}");
                $this->stateStore->markVisitStatus($noRawat, 'NETWORK_UNKNOWN', $msg);
                $this->log->warning("[TX-BUNDLE] {$noRawat}: Uncertain outcome (HTTP {$code}) — marked NETWORK_UNKNOWN (no blind retry).");
                return ['status' => 'network_unknown', 'sent' => $totalSent, 'isolated' => $totalIsolated, 'network_unknown' => true];
            }

            // HTTP 2xx transaction-response
            if (!empty($res['success']) && isset($res['data']['entry']) && is_array($res['data']['entry'])) {
                $totalSent += $this->persistTransactionResponse($chunkEntries, $chunkMetas, $res['data']['entry'], $resolvedByUuid);
                continue;
            }

            // HTTP 400/422: OperationOutcome isolation + duplicate recovery + 1 clean retry or chunk fallback
            if (in_array($code, [400, 422], true)) {
                $issuesByIdx = self::extractFailingIssuesByIndex($res['data'] ?? []);
                $badIndices = array_keys($issuesByIdx);
                if ($badIndices !== []) {
                    $badFullUrls = [];
                    foreach ($badIndices as $idx) {
                        if (isset($chunkMetas[$idx], $chunkEntries[$idx])) {
                            $m = $chunkMetas[$idx];
                            $entryPayload = $chunkEntries[$idx]['resource'] ?? [];
                            $fhirType = (string) ($m['fhir_type'] ?? ($entryPayload['resourceType'] ?? ''));
                            $badUrl = (string) ($chunkEntries[$idx]['fullUrl'] ?? '');
                            $errState = $issuesByIdx[$idx]['state'] ?? $this->classifyFailureState($res);
                            $errMsg = $issuesByIdx[$idx]['reason'] ?? SatuSehatClient::extractErrorMsg($res);

                            // Recover pre-existing duplicate parent (e.g., Device 20002) or active EpisodeOfCare
                            // conflict (Rule Number: 10109/10110) inline so downstream children still succeed.
                            if (is_array($entryPayload) && $fhirType !== '') {
                                $recoveredId = null;
                                if ($fhirType === 'EpisodeOfCare' && self::isEpisodeOfCareConflictMsg($errMsg)) {
                                    $recoveredId = $this->tryRecoverEpisodeOfCareConflict($noRawat, $entryPayload, $errMsg);
                                } elseif ($errState === 'duplicate_remote') {
                                    $recoveredId = $this->tryRecoverDuplicateByIdentifier($fhirType, $entryPayload, $chunkEntries);
                                }
                                if ($recoveredId !== null) {
                                    if ($badUrl !== '') {
                                        $resolvedByUuid[$badUrl] = "{$fhirType}/{$recoveredId}";
                                        $badFullUrls[$badUrl] = true; // Prune redundant POST from clean retry, do NOT hold children!
                                    }
                                    if (!empty($m['persist_keys'])) {
                                        $this->persistId($m['persist_keys'], $recoveredId);
                                    }
                                    $this->stateStore->clearEntryFailure($m['resource_type'], $m['local_key']);
                                    if (!empty($m['canonical_hash'])) {
                                        $this->stateStore->savePayloadHash($m['resource_type'], $m['local_key'], $m['canonical_hash'], 'synced');
                                    }
                                    $totalSent++;
                                    continue;
                                }
                            }

                            $this->stateStore->markEntryFailure($m['resource_type'], $m['local_key'], $errState, $errMsg);
                            if ($badUrl !== '') {
                                $badFullUrls[$badUrl] = true;
                                $heldFullUrls[$badUrl] = true;
                            }
                            $totalIsolated++;
                        }
                    }

                    // Rewrite any urn:uuid whose duplicate parent was just recovered before pruning unrecovered failures
                    if ($resolvedByUuid !== []) {
                        foreach ($chunkEntries as &$ce) {
                            $dummy = false;
                            $ce['resource'] = self::rewriteUuidMap($ce['resource'], $resolvedByUuid, $dummy);
                        }
                        unset($ce);
                    }

                    // Prune only genuinely failed entries (where $heldFullUrls was set); recovered duplicates leave children untouched
                    [$cleanEntries, $cleanMetas] = $this->pruneBadEntriesWithHeld($chunkEntries, $chunkMetas, $badFullUrls, $heldFullUrls);
                    $keptUrls = [];
                    foreach ($cleanEntries as $ke) {
                        if (!empty($ke['fullUrl'])) {
                            $keptUrls[$ke['fullUrl']] = true;
                        }
                    }
                    foreach ($chunkEntries as $ce) {
                        $cu = (string) ($ce['fullUrl'] ?? '');
                        if ($cu !== '' && !isset($keptUrls[$cu]) && !isset($badFullUrls[$cu])) {
                            $heldFullUrls[$cu] = true;
                            $totalIsolated++;
                        }
                    }

                    if (!empty($cleanEntries)) {
                        $retryBundle = $chunkBundle;
                        $retryBundle['entry'] = $cleanEntries;
                        $retryRes = $this->api->postBundle($retryBundle);
                        $retryCode = (int) ($retryRes['code'] ?? 0);

                        if ($retryCode === 0 || $retryCode >= 500) {
                            $this->stateStore->markVisitStatus($noRawat, 'NETWORK_UNKNOWN', "Clean retry HTTP {$retryCode}");
                            return ['status' => 'network_unknown', 'sent' => $totalSent, 'isolated' => $totalIsolated, 'network_unknown' => true];
                        }

                        if (!empty($retryRes['success']) && isset($retryRes['data']['entry'])) {
                            $totalSent += $this->persistTransactionResponse($cleanEntries, $cleanMetas, $retryRes['data']['entry'], $resolvedByUuid);
                            continue;
                        }

                        $fb = $this->fallbackPerResourceChunk($noRawat, $cleanEntries, $cleanMetas, $resolvedByUuid, $heldFullUrls);
                        $totalSent += $fb['sent'];
                        $totalIsolated += $fb['isolated'];
                        if ($fb['network_unknown']) {
                            return ['status' => 'network_unknown', 'sent' => $totalSent, 'isolated' => $totalIsolated, 'network_unknown' => true];
                        }
                    }
                    continue;
                }

                $fb = $this->fallbackPerResourceChunk($noRawat, $chunkEntries, $chunkMetas, $resolvedByUuid, $heldFullUrls);
                $totalSent += $fb['sent'];
                $totalIsolated += $fb['isolated'];
                if ($fb['network_unknown']) {
                    return ['status' => 'network_unknown', 'sent' => $totalSent, 'isolated' => $totalIsolated, 'network_unknown' => true];
                }
                continue;
            }

            // Other non-retryable failure (e.g. 401/403)
            $this->stateStore->markVisitStatus($noRawat, 'PARTIAL_ERROR', "HTTP {$code}");
            return ['status' => 'failed', 'sent' => $totalSent, 'isolated' => $totalIsolated, 'network_unknown' => false];
        }

        $hasPartial = !empty($builtVisit['held']) || $totalIsolated > 0;
        $this->stateStore->markVisitStatus($noRawat, $hasPartial ? 'PARTIAL_ERROR' : 'DONE', $totalIsolated > 0 ? "Isolated {$totalIsolated} entry" : null);
        return [
            'status'          => $totalSent > 0 ? ($hasPartial ? 'partial' : 'success') : ($totalIsolated > 0 ? 'failed' : 'success'),
            'sent'            => $totalSent,
            'isolated'        => $totalIsolated,
            'network_unknown' => false,
        ];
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

    private function fallbackPerResourceChunk(
        string $noRawat,
        array $entries,
        array $metas,
        array &$resolvedByUuid,
        array &$heldFullUrls
    ): array {
        $sent = 0;
        $isolated = 0;
        $networkUnknown = false;

        foreach ($entries as $i => $entry) {
            $meta = $metas[$i] ?? null;
            $payload = $entry['resource'] ?? null;
            $fullUrl = (string) ($entry['fullUrl'] ?? '');
            if ($meta === null || !is_array($payload)) {
                continue;
            }

            // Rewrite any urn:uuid referencing already-sent parents across chunks or fallback loop
            $unresolvedDep = false;
            $payload = self::rewriteUuidMap($payload, $resolvedByUuid, $unresolvedDep);
            if ($unresolvedDep) {
                if ($fullUrl !== '') {
                    $heldFullUrls[$fullUrl] = true;
                }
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
                $this->stateStore->clearEntryFailure($meta['resource_type'], $meta['local_key']);
                if (!empty($meta['canonical_hash'])) {
                    $this->stateStore->savePayloadHash($meta['resource_type'], $meta['local_key'], $meta['canonical_hash'], 'synced');
                }
                $sent++;
            } else {
                $state = $this->classifyFailureState($res);
                $errMsg = SatuSehatClient::extractErrorMsg($res);
                $recoveredId = null;
                if ($fhirType === 'EpisodeOfCare' && self::isEpisodeOfCareConflictMsg($errMsg)) {
                    $recoveredId = $this->tryRecoverEpisodeOfCareConflict($noRawat, $payload, $errMsg);
                } elseif ($state === 'duplicate_remote') {
                    $recoveredId = $this->tryRecoverDuplicateByIdentifier($fhirType, $payload, $entries);
                }
                if ($recoveredId !== null) {
                    if ($fullUrl !== '') {
                        $resolvedByUuid[$fullUrl] = "{$fhirType}/{$recoveredId}";
                    }
                    if (!empty($meta['persist_keys'])) {
                        $this->persistId($meta['persist_keys'], $recoveredId);
                    }
                    $this->stateStore->clearEntryFailure($meta['resource_type'], $meta['local_key']);
                    if (!empty($meta['canonical_hash'])) {
                        $this->stateStore->savePayloadHash($meta['resource_type'], $meta['local_key'], $meta['canonical_hash'], 'synced');
                    }
                    $sent++;
                    continue;
                }
                $this->stateStore->markEntryFailure($meta['resource_type'], $meta['local_key'], $state, $errMsg);
                if ($fullUrl !== '') {
                    $heldFullUrls[$fullUrl] = true;
                }
                $isolated++;
            }
        }

        return [
            'sent'            => $sent,
            'isolated'        => $isolated,
            'network_unknown' => $networkUnknown,
        ];
    }

    private function persistTransactionResponse(array $reqEntries, array $metas, array $respEntries, array &$resolvedByUuid = []): int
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
            $reqFullUrl = (string) ($reqEntries[$idx]['fullUrl'] ?? '');
            $fhirType = (string) ($meta['fhir_type'] ?? ($reqEntries[$idx]['resource']['resourceType'] ?? ''));
            if ($reqFullUrl !== '' && $fhirType !== '') {
                $resolvedByUuid[$reqFullUrl] = "{$fhirType}/{$id}";
            }
            if (!empty($meta['persist_keys'])) {
                $this->persistId($meta['persist_keys'], $id);
            }
            $this->stateStore->clearEntryFailure($meta['resource_type'], $meta['local_key']);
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
     * Extract Bundle.entry[N] indices mapped to each entry's specific failure state & diagnostics.
     *
     * Handles both direct `Bundle.entry[N]` issues and SATUSEHAT's paired pattern where an
     * unindexed root issue (e.g. Rule 10480 on `MedicationStatement.dosage[...]`) is followed
     * by a wrapper issue referencing `Bundle.entry[N]` with `RuleNumber: 20013` ("due to previous error").
     *
     * @return array<int, array{state:string, reason:string}>
     */
    public static function extractFailingIssuesByIndex(array $data): array
    {
        $issues = $data['issue'] ?? [];
        if (!is_array($issues)) {
            return [];
        }

        $result = [];
        $lastUnindexed = null;
        foreach ($issues as $issue) {
            if (!is_array($issue)) {
                continue;
            }
            $msg = trim((string) ($issue['details']['text'] ?? ($issue['diagnostics'] ?? 'Unknown error')));
            $candidates = [];
            if (!empty($issue['expression']) && is_array($issue['expression'])) {
                $candidates = array_merge($candidates, $issue['expression']);
            }
            if (!empty($issue['location']) && is_array($issue['location'])) {
                $candidates = array_merge($candidates, $issue['location']);
            }
            $candidates[] = (string) ($issue['diagnostics'] ?? '');
            $candidates[] = (string) ($issue['details']['text'] ?? '');

            $foundIdx = [];
            foreach ($candidates as $text) {
                if (is_string($text) && preg_match_all('/(?:Bundle\.)?entry\[(\d+)\]/i', $text, $m)) {
                    foreach ($m[1] as $rawIdx) {
                        $foundIdx[(int) $rawIdx] = (int) $rawIdx;
                    }
                }
            }

            if ($foundIdx === []) {
                $lastUnindexed = ['state' => self::classifyMessageState($msg), 'reason' => $msg];
                continue;
            }

            // If wrapper issue is purely "due to previous error (RuleNumber: 20013)", inherit preceding unindexed root cause
            $effectiveMsg = $msg;
            if (
                $lastUnindexed !== null
                && (str_contains($msg, 'due to previous error') || str_contains($msg, 'RuleNumber: 20013'))
            ) {
                $effectiveMsg = $lastUnindexed['reason'];
                $state = $lastUnindexed['state'];
            } else {
                $state = self::classifyMessageState($effectiveMsg);
            }
            $lastUnindexed = null;

            foreach ($foundIdx as $idx) {
                if (!isset($result[$idx])) {
                    $result[$idx] = ['state' => $state, 'reason' => $effectiveMsg];
                }
            }
        }
        return $result;
    }

    /**
     * Extract Bundle.entry[N] indices from OperationOutcome.
     *
     * @return list<int>
     */
    public static function extractFailingIndices(array $data): array
    {
        return array_keys(self::extractFailingIssuesByIndex($data));
    }

    private static function classifyMessageState(string $msg): string
    {
        $classified = SatuSehatClient::classifyError(['code' => 400, 'data' => ['issue' => [['details' => ['text' => $msg]]]]]);
        return match ($classified) {
            'duplicate'                                    => 'duplicate_remote',
            'invalid_code', 'failed_rule', 'privacy_error' => $classified,
            default                                        => 'invalid_code',
        };
    }

    private function pruneBadEntriesWithHeld(array $entries, array $metas, array $dropUrls, array $cascadeUrls): array
    {
        $held = $cascadeUrls;
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($entries as $entry) {
                $url = (string) ($entry['fullUrl'] ?? '');
                if (isset($held[$url]) || isset($dropUrls[$url])) {
                    continue;
                }
                if (self::referencesAny($entry['resource'] ?? [], $held)) {
                    $held[$url] = true;
                    $changed = true;
                }
            }
        }

        $cleanEntries = [];
        $cleanMetas = [];
        foreach ($entries as $i => $entry) {
            $url = (string) ($entry['fullUrl'] ?? '');
            if (!isset($dropUrls[$url]) && !isset($held[$url])) {
                $cleanEntries[] = $entry;
                $cleanMetas[] = $metas[$i];
            }
        }
        return [$cleanEntries, $cleanMetas];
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

    private function tryRecoverDuplicateByIdentifier(string $fhirType, array $payload, array $contextEntries = []): ?string
    {
        $idNode = $payload['identifier'] ?? null;
        if (is_array($idNode)) {
            $first = isset($idNode['system']) ? $idNode : ($idNode[0] ?? null);
            if (is_array($first) && !empty($first['system']) && !empty($first['value'])) {
                $system = (string) $first['system'];
                $value  = (string) $first['value'];

                // SATUSEHAT Kemenkes rejects pipe ('|') inside identifier token value with HTTP 400 invalid_query.
                // Never hit GET /<Type>?identifier=... when value contains '|'; use live-verified fallback queries.
                if (str_contains($value, '|')) {
                    $found = $this->tryRecoverDuplicateWithPipeFallback($fhirType, $payload, $system, $value, $contextEntries);
                    if ($found !== null) {
                        return $found;
                    }
                } else {
                    $query = urlencode($system . '|' . $value);
                    $res = $this->api->get("/{$fhirType}?identifier={$query}");
                    if (!empty($res['success']) && !empty($res['data']['entry'][0]['resource']['id'])) {
                        return (string) $res['data']['entry'][0]['resource']['id'];
                    }
                }
            }
        }

        // Fallback for Playbook resources created without an identifier (e.g. Procedure, Observation,
        // ServiceRequest, RiskAssessment, Goal, MedicationAdministration, NutritionOrder).
        return $this->tryRecoverDuplicateByContext($fhirType, $payload, $contextEntries);
    }

    private function tryRecoverDuplicateByContext(string $fhirType, array $payload, array $contextEntries = []): ?string
    {
        $encId = self::extractRefId($payload['encounter']['reference'] ?? null, 'Encounter')
            ?? self::extractRefId($payload['context']['reference'] ?? null, 'Encounter');
        $patId = self::extractRefId($payload['subject']['reference'] ?? null, 'Patient')
            ?? self::extractRefId($payload['patient']['reference'] ?? null, 'Patient')
            ?? $this->extractPatientIdFromContext($contextEntries);
        $targetCode = (string) ($payload['code']['coding'][0]['code'] ?? '');

        if ($fhirType === 'Procedure' && $encId !== null && $targetCode !== '') {
            $res = $this->cachedGet("/Procedure?encounter={$encId}&_count=100");
            $targetDt = (string) ($payload['performedPeriod']['start'] ?? ($payload['performedDateTime'] ?? ''));
            return self::matchByCodeAndTime($res, $targetCode, ['performedPeriod.start', 'performedDateTime'], $targetDt, true);
        }

        if ($fhirType === 'Observation' && $encId !== null && $targetCode !== '') {
            $res = $this->cachedGet("/Observation?encounter={$encId}&code=" . urlencode($targetCode) . '&_count=100');
            $targetDt = (string) ($payload['effectiveDateTime'] ?? '');
            $exact = self::matchByCodeAndTime($res, $targetCode, ['effectiveDateTime'], $targetDt, false);
            if ($exact !== null) {
                return $exact;
            }
            // Fallback ±60s window ONLY when a single unique candidate matches on encounter + code
            return self::matchByCodeAndTimeWindow($res, $targetCode, ['effectiveDateTime'], $targetDt, 60);
        }

        if ($fhirType === 'ServiceRequest' && $encId !== null && $targetCode !== '') {
            $res = $this->cachedGet("/ServiceRequest?encounter={$encId}&_count=100");
            $targetDt = (string) ($payload['authoredOn'] ?? '');
            $exact = self::matchByCodeAndTime($res, $targetCode, ['authoredOn'], $targetDt, true);
            if ($exact !== null) {
                return $exact;
            }
            // For SKDP/SPRI entries without authoredOn, disambiguate using occurrenceDateTime / note / patientInstruction
            return self::matchServiceRequestFallback($res, $payload, $targetCode);
        }

        if ($fhirType === 'RiskAssessment' && $patId !== null && $encId !== null) {
            $res = $this->cachedGet("/RiskAssessment?subject={$patId}&_count=100");
            $targetDt = (string) ($payload['occurrenceDateTime'] ?? '');
            $candidates = [];
            foreach ($res['data']['entry'] ?? [] as $entry) {
                $r = $entry['resource'] ?? null;
                if (!is_array($r) || empty($r['id'])) {
                    continue;
                }
                if (($r['encounter']['reference'] ?? '') !== "Encounter/{$encId}") {
                    continue;
                }
                $rc = (string) ($r['code']['coding'][0]['code'] ?? '');
                if ($targetCode !== '' && $rc !== '' && $rc !== $targetCode) {
                    continue;
                }
                $rdt = (string) ($r['occurrenceDateTime'] ?? '');
                if ($targetDt !== '' && $rdt !== '' && self::isoEpochEquals($targetDt, $rdt)) {
                    return (string) $r['id'];
                }
                $candidates[] = (string) $r['id'];
            }
            return count($candidates) === 1 ? $candidates[0] : null;
        }

        if ($fhirType === 'Goal' && $patId !== null) {
            $res = $this->cachedGet("/Goal?subject={$patId}&_count=100");
            $targetDesc = strtolower(trim((string) ($payload['description']['text'] ?? '')));
            $targetStart = (string) ($payload['startDate'] ?? '');
            $candidates = [];
            foreach ($res['data']['entry'] ?? [] as $entry) {
                $r = $entry['resource'] ?? null;
                if (!is_array($r) || empty($r['id'])) {
                    continue;
                }
                $rd = strtolower(trim((string) ($r['description']['text'] ?? '')));
                $rs = (string) ($r['startDate'] ?? '');
                if ($targetDesc !== '' && $rd === $targetDesc && ($targetStart === '' || $rs === $targetStart)) {
                    return (string) $r['id'];
                }
                if ($targetStart !== '' && $rs === $targetStart) {
                    $candidates[] = (string) $r['id'];
                }
            }
            return count($candidates) === 1 ? $candidates[0] : null;
        }

        if ($fhirType === 'MedicationAdministration' && $patId !== null && $encId !== null) {
            $targetDt = (string) ($payload['effectiveDateTime'] ?? '');
            $targetKfa = (string) ($payload['contained'][0]['code']['coding'][0]['code'] ?? '');
            $nextEp = "/MedicationAdministration?subject={$patId}&_count=100";
            $pages = 0;
            $candidates = [];
            while ($nextEp !== null && $pages < 5) {
                $pages++;
                $res = $this->cachedGet($nextEp);
                if (empty($res['success']) || !is_array($res['data'] ?? null)) {
                    break;
                }
                foreach ($res['data']['entry'] ?? [] as $entry) {
                    $r = $entry['resource'] ?? null;
                    if (!is_array($r) || empty($r['id'])) {
                        continue;
                    }
                    if (($r['context']['reference'] ?? '') !== "Encounter/{$encId}") {
                        continue;
                    }
                    $rKfa = (string) ($r['contained'][0]['code']['coding'][0]['code'] ?? '');
                    if ($targetKfa !== '' && $rKfa !== '' && $rKfa !== $targetKfa) {
                        continue;
                    }
                    $rdt = (string) ($r['effectiveDateTime'] ?? '');
                    if ($targetDt !== '' && $rdt !== '' && self::isoEpochEquals($targetDt, $rdt)) {
                        return (string) $r['id'];
                    }
                    $candidates[] = (string) $r['id'];
                }
                $nextEp = self::extractNextRelativeUrl($res['data']);
            }
            return count($candidates) === 1 ? $candidates[0] : null;
        }

        if ($fhirType === 'NutritionOrder' && $encId !== null) {
            $res = $this->cachedGet("/NutritionOrder?encounter={$encId}&_count=100");
            $targetDt = (string) ($payload['dateTime'] ?? '');
            $candidates = [];
            foreach ($res['data']['entry'] ?? [] as $entry) {
                $r = $entry['resource'] ?? null;
                if (!is_array($r) || empty($r['id'])) {
                    continue;
                }
                $rdt = (string) ($r['dateTime'] ?? '');
                if ($targetDt !== '' && $rdt !== '' && self::isoEpochEquals($targetDt, $rdt)) {
                    return (string) $r['id'];
                }
                $candidates[] = (string) $r['id'];
            }
            return count($candidates) === 1 ? $candidates[0] : null;
        }

        return null;
    }

    /**
     * @param list<string> $timePaths
     */
    private static function matchByCodeAndTime(
        array $res,
        string $targetCode,
        array $timePaths,
        string $targetDt,
        bool $allowSingleCodeMatch
    ): ?string {
        if (empty($res['success']) || empty($res['data']['entry']) || !is_array($res['data']['entry'])) {
            return null;
        }
        $codeMatches = [];
        foreach ($res['data']['entry'] as $entry) {
            $r = $entry['resource'] ?? null;
            if (!is_array($r) || empty($r['id'])) {
                continue;
            }
            $rc = (string) ($r['code']['coding'][0]['code'] ?? '');
            if ($rc !== $targetCode) {
                continue;
            }
            $codeMatches[] = (string) $r['id'];
            if ($targetDt !== '') {
                foreach ($timePaths as $tp) {
                    $val = $tp === 'performedPeriod.start'
                        ? (string) ($r['performedPeriod']['start'] ?? '')
                        : (string) ($r[$tp] ?? '');
                    if ($val !== '' && self::isoEpochEquals($targetDt, $val)) {
                        return (string) $r['id'];
                    }
                }
            }
        }
        return ($allowSingleCodeMatch && count($codeMatches) === 1) ? $codeMatches[0] : null;
    }

    private static function matchByCodeAndTimeWindow(
        array $res,
        string $targetCode,
        array $timePaths,
        string $targetDt,
        int $windowSeconds
    ): ?string {
        if ($targetDt === '' || empty($res['success']) || empty($res['data']['entry']) || !is_array($res['data']['entry'])) {
            return null;
        }
        $targetTs = strtotime($targetDt);
        if ($targetTs === false) {
            return null;
        }
        $matches = [];
        foreach ($res['data']['entry'] as $entry) {
            $r = $entry['resource'] ?? null;
            if (!is_array($r) || empty($r['id'])) {
                continue;
            }
            if ((string) ($r['code']['coding'][0]['code'] ?? '') !== $targetCode) {
                continue;
            }
            foreach ($timePaths as $tp) {
                $val = $tp === 'performedPeriod.start'
                    ? (string) ($r['performedPeriod']['start'] ?? '')
                    : (string) ($r[$tp] ?? '');
                if ($val === '') {
                    continue;
                }
                $ts = strtotime($val);
                if ($ts !== false && abs($ts - $targetTs) <= $windowSeconds) {
                    $matches[(string) $r['id']] = true;
                    break;
                }
            }
        }
        return count($matches) === 1 ? (string) array_key_first($matches) : null;
    }

    private static function matchServiceRequestFallback(array $res, array $payload, string $targetCode): ?string
    {
        if (empty($res['success']) || empty($res['data']['entry']) || !is_array($res['data']['entry'])) {
            return null;
        }
        $targetText = trim((string) ($payload['code']['text'] ?? ''));
        $targetOcc = (string) ($payload['occurrenceDateTime'] ?? '');
        $occCandidates = [];
        foreach ($res['data']['entry'] as $entry) {
            $r = $entry['resource'] ?? null;
            if (!is_array($r) || empty($r['id'])) {
                continue;
            }
            if ((string) ($r['code']['coding'][0]['code'] ?? '') !== $targetCode) {
                continue;
            }
            $rText = trim((string) ($r['code']['text'] ?? ''));
            if ($targetText !== '' && $rText !== '' && strcasecmp($rText, $targetText) === 0) {
                return (string) $r['id'];
            }
            $rOcc = (string) ($r['occurrenceDateTime'] ?? '');
            if ($targetOcc !== '' && $rOcc !== '' && self::isoEpochEquals($targetOcc, $rOcc)) {
                $occCandidates[(string) $r['id']] = true;
            }
        }
        return count($occCandidates) === 1 ? (string) array_key_first($occCandidates) : null;
    }

    private static function extractNextRelativeUrl(array $bundle): ?string
    {
        foreach ($bundle['link'] ?? [] as $link) {
            if (($link['relation'] ?? '') === 'next' && !empty($link['url']) && is_string($link['url'])) {
                $url = $link['url'];
                if (preg_match('#/fhir-r4/v1(/.*)$#', $url, $m)) {
                    return $m[1];
                }
                if (str_starts_with($url, '/')) {
                    return $url;
                }
            }
        }
        return null;
    }

    private static function isoEpochEquals(string $a, string $b): bool
    {
        $ta = strtotime($a);
        $tb = strtotime($b);
        return $ta !== false && $tb !== false && $ta === $tb;
    }

    private function tryRecoverDuplicateWithPipeFallback(
        string $fhirType,
        array $payload,
        string $system,
        string $value,
        array $contextEntries
    ): ?string {
        if ($fhirType === 'Device') {
            // 1. Prefer sibling DeviceUseStatement lookup by Patient (exact match on identifier.value -> device.reference)
            $patId = $this->extractPatientIdFromContext($contextEntries);
            if ($patId !== null) {
                $dusRes = $this->cachedGet("/DeviceUseStatement?subject={$patId}&_count=100");
                if (!empty($dusRes['success']) && !empty($dusRes['data']['entry']) && is_array($dusRes['data']['entry'])) {
                    foreach ($dusRes['data']['entry'] as $entry) {
                        $r = $entry['resource'] ?? null;
                        if (is_array($r) && self::matchesIdentifierValue($r, $value)) {
                            $devId = self::extractRefId($r['device']['reference'] ?? null, 'Device');
                            if ($devId !== null) {
                                return $devId;
                            }
                        }
                    }
                }
            }

            // 2. Fallback: recent organization Devices sorted newest-first
            if ($this->orgId !== '') {
                $devRes = $this->cachedGet("/Device?organization={$this->orgId}&_sort=-_lastUpdated&_count=100");
                $found = self::findMatchingResourceId($devRes, $system, $value);
                if ($found !== null) {
                    return $found;
                }

                $deviceName = trim((string) ($payload['deviceName'][0]['name'] ?? ''));
                if ($deviceName !== '') {
                    $firstToken = preg_split('/\s+/', $deviceName)[0] ?? $deviceName;
                    if ($firstToken !== '') {
                        $nameRes = $this->cachedGet("/Device?organization={$this->orgId}&device-name=" . urlencode($firstToken) . "&_sort=-_lastUpdated&_count=100");
                        $found = self::findMatchingResourceId($nameRes, $system, $value);
                        if ($found !== null) {
                            return $found;
                        }
                    }
                }
            }
            return null;
        }

        if ($fhirType === 'DeviceUseStatement') {
            $patId = self::extractRefId($payload['subject']['reference'] ?? null, 'Patient');
            if ($patId === null) {
                return null;
            }
            $res = $this->cachedGet("/DeviceUseStatement?subject={$patId}&_count=100");
            return self::findMatchingResourceId($res, $system, $value);
        }

        if ($fhirType === 'MedicationStatement') {
            $patId = self::extractRefId($payload['subject']['reference'] ?? null, 'Patient');
            if ($patId === null) {
                return null;
            }
            $encId = self::extractRefId($payload['context']['reference'] ?? null, 'Encounter');
            $ep = "/MedicationStatement?subject={$patId}" . ($encId !== null ? "&context={$encId}" : '') . '&_count=100';
            $res = $this->cachedGet($ep);
            return self::findMatchingResourceId($res, $system, $value);
        }

        if ($fhirType === 'Composition') {
            $encId = self::extractRefId($payload['encounter']['reference'] ?? null, 'Encounter');
            if ($encId === null) {
                return null;
            }
            $res = $this->cachedGet("/Composition?encounter={$encId}&_count=100");
            return self::findMatchingResourceId($res, $system, $value);
        }

        return null;
    }

    private function cachedGet(string $endpoint): array
    {
        if (array_key_exists($endpoint, $this->lookupCache)) {
            return $this->lookupCache[$endpoint];
        }
        $res = $this->api->get($endpoint);
        if (!empty($res['success'])) {
            $this->lookupCache[$endpoint] = $res;
        }
        return $res;
    }

    private static function isEpisodeOfCareConflictMsg(string $msg): bool
    {
        return stripos($msg, '10109') !== false
            || stripos($msg, '10110') !== false
            || stripos($msg, 'found duplicated EpisodeOfCare') !== false
            || stripos($msg, 'found another EpisodeOfCare') !== false;
    }

    /**
     * Resolve EpisodeOfCare POST conflict (Rule Number: 10109/10110):
     *  - Tier 0: identifier match (same no_rawat) -> reuse ID
     *  - Tier 1/2: active EoC of same type (own org or cross-org) -> PATCH finished -> re-POST
     */
    private function tryRecoverEpisodeOfCareConflict(string $noRawat, array $payload, string $errMsg): ?string
    {
        if ($this->orgId !== '') {
            $ident = urlencode("http://sys-ids.kemkes.go.id/episode-of-care/{$this->orgId}|{$noRawat}");
            $t0 = $this->api->get("/EpisodeOfCare?identifier={$ident}");
            if (!empty($t0['success']) && !empty($t0['data']['entry'][0]['resource']['id'])) {
                return (string) $t0['data']['entry'][0]['resource']['id'];
            }
        }

        $patId = self::extractRefId($payload['patient']['reference'] ?? null, 'Patient');
        $typeCode = (string) ($payload['type'][0]['coding'][0]['code'] ?? '');
        if ($patId === null || $typeCode === '') {
            return null;
        }

        $closedAny = false;
        $listRes = $this->api->get("/EpisodeOfCare?patient={$patId}&status=active&_count=50");
        if (!empty($listRes['success']) && !empty($listRes['data']['entry']) && is_array($listRes['data']['entry'])) {
            foreach ($listRes['data']['entry'] as $entry) {
                $r = $entry['resource'] ?? [];
                $cid = (string) ($r['id'] ?? '');
                $cType = (string) ($r['type'][0]['coding'][0]['code'] ?? '');
                if ($cid === '' || ($r['status'] ?? '') !== 'active' || $cType !== $typeCode) {
                    continue;
                }
                $ops = [];
                if (!empty($r['patient'])) {
                    $ops[] = ['op' => 'replace', 'path' => '/patient', 'value' => $r['patient']];
                }
                $ops[] = ['op' => 'replace', 'path' => '/status', 'value' => 'finished'];
                $periodStart = (string) ($r['period']['start'] ?? '');
                if ($periodStart !== '') {
                    try {
                        $startDt = new \DateTime($periodStart);
                        $now = new \DateTime('now', new \DateTimeZone('UTC'));
                        $diff = $now->diff($startDt);
                        $endDt = ($diff->days > 1 || $diff->invert === 1)
                            ? (clone $startDt)->modify('+1 day')
                            : $now;
                        $ops[] = ['op' => 'replace', 'path' => '/period/end', 'value' => $endDt->format('Y-m-d\TH:i:s+00:00')];
                    } catch (\Throwable $e) {
                        // Leave status-only patch if period.start unparseable
                    }
                }
                $remoteOrg = (string) ($r['managingOrganization']['reference'] ?? 'unknown');
                $patchRes = $this->api->patch("/EpisodeOfCare/{$cid}", $ops, null);
                if (!empty($patchRes['success'])) {
                    $this->log->info("[TX-EOC] {$noRawat}: Closed conflicting active EpisodeOfCare/{$cid} ({$remoteOrg}, type={$typeCode}) -> finished.");
                    $closedAny = true;
                } else {
                    $this->log->warning("[TX-EOC] {$noRawat}: Failed closing conflicting EpisodeOfCare/{$cid} ({$remoteOrg}): " . SatuSehatClient::extractErrorMsg($patchRes));
                }
            }
        }

        if (!$closedAny) {
            return null;
        }

        $repost = $this->api->post('/EpisodeOfCare', $payload);
        if (!empty($repost['success']) && !empty($repost['data']['id'])) {
            $newId = (string) $repost['data']['id'];
            $this->log->info("[TX-EOC] {$noRawat}: Re-POST /EpisodeOfCare succeeded -> {$newId}");
            return $newId;
        }
        $this->log->warning("[TX-EOC] {$noRawat}: Re-POST /EpisodeOfCare failed after closing conflict: " . SatuSehatClient::extractErrorMsg($repost));
        return null;
    }

    private function extractPatientIdFromContext(array $contextEntries): ?string
    {
        foreach ($contextEntries as $entry) {
            $res = is_array($entry) ? ($entry['resource'] ?? $entry) : null;
            if (!is_array($res)) {
                continue;
            }
            $patId = self::extractRefId($res['subject']['reference'] ?? null, 'Patient')
                ?? self::extractRefId($res['patient']['reference'] ?? null, 'Patient');
            if ($patId !== null) {
                return $patId;
            }
        }
        return null;
    }

    private static function extractRefId(mixed $ref, string $expectedType): ?string
    {
        if (!is_string($ref) || $ref === '' || str_starts_with($ref, 'urn:uuid:')) {
            return null;
        }
        $prefix = $expectedType . '/';
        if (!str_starts_with($ref, $prefix)) {
            return null;
        }
        $id = trim(substr($ref, strlen($prefix)));
        if ($id === '' || $id === '-' || str_starts_with($id, 'ref:')) {
            return null;
        }
        return $id;
    }

    private static function findMatchingResourceId(array $res, string $system, string $value): ?string
    {
        if (empty($res['success']) || empty($res['data']['entry']) || !is_array($res['data']['entry'])) {
            return null;
        }
        foreach ($res['data']['entry'] as $entry) {
            $r = $entry['resource'] ?? null;
            if (is_array($r) && !empty($r['id']) && self::matchesIdentifier($r, $system, $value)) {
                return (string) $r['id'];
            }
        }
        return null;
    }

    private static function matchesIdentifier(array $resource, string $system, string $value): bool
    {
        $idNode = $resource['identifier'] ?? null;
        if (!is_array($idNode)) {
            return false;
        }
        $list = isset($idNode['value']) ? [$idNode] : $idNode;
        foreach ($list as $item) {
            if (!is_array($item)) {
                continue;
            }
            if ((string) ($item['value'] ?? '') === $value && ($system === '' || (string) ($item['system'] ?? '') === $system)) {
                return true;
            }
        }
        return false;
    }

    private static function matchesIdentifierValue(array $resource, string $value): bool
    {
        return self::matchesIdentifier($resource, '', $value);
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
