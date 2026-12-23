<?php

declare(strict_types=1);

/**
 * Phase2BatchDispatcher — Delta-hash gate and grouped FHIR Transaction PUT
 * dispatcher for PHASE 2 updates (`PUT`/`PATCH` on existing IHS IDs).
 *
 * SATUSEHAT gateway notes (verified against live API):
 *  - `Bundle (type: batch)` returns empty `entry: []` on SATUSEHAT Kemenkes;
 *    grouped updates MUST use `Bundle (type: transaction)` with unique `fullUrl`
 *    elements (Rule 20021) and unique `Resource/{id}` targets per Bundle.
 *  - `EpisodeOfCare` always executes as targeted HTTP PATCH (`application/json-patch+json`).
 *  - Identical canonical payload hashes are skipped with zero HTTP hits.
 *  - When a grouped `transaction` PUT chunk fails validation/conflict (400/409/422),
 *    items fall back individually (using `putWithPatchFallback` for Encounter,
 *    Condition, AllergyIntolerance) so one bad record never blocks healthy peers.
 */
final class Phase2BatchDispatcher
{
    private const PATCH_FALLBACK_TYPES = [
        'Encounter',
        'Condition',
        'AllergyIntolerance',
    ];

    private SatuSehatClient $api;
    private OrchestratorStateStore $stateStore;
    private Logger $log;
    private int $maxBatchEntries;

    /** @var list<array> */
    private array $patchQueue = [];
    /** @var array<string, array> keyed by "{fhirType}/{existingId}" to prevent duplicate-target error */
    private array $putQueue = [];
    /** @var array<string, string> per-instance cache for Rule 20007 GET verification ('exists'|'missing'|'unknown') */
    private array $verifiedNotFoundCache = [];
    private int $skippedCount = 0;

    public function __construct(
        SatuSehatClient $api,
        OrchestratorStateStore $stateStore,
        Logger $log,
        int $maxBatchEntries = 25
    ) {
        $this->api = $api;
        $this->stateStore = $stateStore;
        $this->log = $log;
        $this->maxBatchEntries = max(1, min(100, $maxBatchEntries));
    }

    public function getSkippedCount(): int
    {
        return $this->skippedCount;
    }

    public function getPendingCount(): int
    {
        return count($this->patchQueue) + count($this->putQueue);
    }

    /**
     * Queue an update item only if its canonical payload hash changed.
     */
    public function enqueueIfChanged(array $item): bool
    {
        $resourceType = (string) ($item['resource_type'] ?? '');
        $fhirType     = (string) ($item['fhir_type'] ?? ($item['payload']['resourceType'] ?? $resourceType));
        $localKey     = (string) ($item['local_key'] ?? '');
        $existingId   = trim((string) ($item['existing_id'] ?? ''));
        $payload      = $item['payload'] ?? null;

        if ($resourceType === '' || $localKey === '' || $existingId === '' || !is_array($payload) || empty($payload['resourceType'])) {
            return false;
        }
        if ($this->stateStore->isEntryBlocked($resourceType, $localKey)) {
            $this->skippedCount++;
            return false;
        }

        $payload['id'] = $existingId;
        $hash = OrchestratorStateStore::canonicalHash($payload);
        $prevHash = $this->stateStore->getPayloadHash($resourceType, $localKey);
        if ($prevHash !== null && hash_equals($prevHash, $hash)) {
            $this->skippedCount++;
            return false;
        }

        $entry = [
            'resource_type' => $resourceType,
            'fhir_type'     => $fhirType,
            'local_key'     => $localKey,
            'existing_id'   => $existingId,
            'payload'       => $payload,
            'patch_ops'     => $item['patch_ops'] ?? null,
            'hash'          => $hash,
        ];

        $targetKey = "{$fhirType}/{$existingId}";
        if ($fhirType === 'EpisodeOfCare' && !empty($entry['patch_ops']) && is_array($entry['patch_ops'])) {
            $this->patchQueue[$targetKey] = $entry;
        } else {
            // Deduplicate by Resource/id within the pending queue so HAPI never
            // rejects multiple write operations on the same resource in 1 Bundle.
            $this->putQueue[$targetKey] = $entry;
        }

        return true;
    }

    /**
     * Flush queued updates when queue reaches maxBatchEntries.
     *
     * @return array{updated:int, failed:int, skipped:int}
     */
    public function flushIfReady(bool $dryRun = false): array
    {
        if (count($this->putQueue) >= $this->maxBatchEntries) {
            return $this->flush($dryRun);
        }
        return ['updated' => 0, 'failed' => 0, 'skipped' => 0];
    }

    /**
     * Flush all pending PATCH and grouped PUT-transaction updates.
     *
     * @return array{updated:int, failed:int, skipped:int}
     */
    public function flush(bool $dryRun = false): array
    {
        $updated = 0;
        $failed  = 0;
        $skipped = $this->skippedCount;

        if ($dryRun) {
            $this->patchQueue = [];
            $this->putQueue = [];
            return ['updated' => 0, 'failed' => 0, 'skipped' => $skipped];
        }

        // 1. Direct targeted PATCH items (EpisodeOfCare)
        foreach (array_values($this->patchQueue) as $item) {
            $endpoint = '/' . $item['fhir_type'] . '/' . $item['existing_id'];
            $res = $this->api->patch($endpoint, $item['patch_ops'], null);
            if (!empty($res['success'])) {
                $this->stateStore->clearEntryFailure($item['resource_type'], $item['local_key']);
                $this->stateStore->savePayloadHash($item['resource_type'], $item['local_key'], $item['hash'], 'synced');
                $updated++;
            } elseif ($item['fhir_type'] === 'EpisodeOfCare' && $this->tryResolveEpisodeOfCarePatchConflict($item, $res)) {
                $this->stateStore->clearEntryFailure($item['resource_type'], $item['local_key']);
                $this->stateStore->savePayloadHash($item['resource_type'], $item['local_key'], $item['hash'], 'synced');
                $updated++;
            } else {
                $this->recordEntryFailure($item, $res);
                $failed++;
            }
        }
        $this->patchQueue = [];

        // 2. Chunked Bundle (type: transaction) for PUT updates
        $chunks = array_chunk(array_values($this->putQueue), $this->maxBatchEntries);
        $this->putQueue = [];

        foreach ($chunks as $chunk) {
            $bundle = [
                'resourceType' => 'Bundle',
                'type'         => 'transaction',
                'entry'        => [],
            ];
            foreach ($chunk as $item) {
                $bundle['entry'][] = [
                    'fullUrl'  => 'urn:uuid:' . self::genUuid(),
                    'resource' => $item['payload'],
                    'request'  => [
                        'method' => 'PUT',
                        'url'    => $item['fhir_type'] . '/' . $item['existing_id'],
                    ],
                ];
            }

            $res = $this->api->postBundle($bundle);
            $code = (int) ($res['code'] ?? 0);

            if ($code === 0 || $code >= 500) {
                $this->log->warning("[BATCH-P2] Transaction PUT uncertain (HTTP {$code}) for " . count($chunk) . " entries — will retry next cycle.");
                $failed += count($chunk);
                continue;
            }

            if (!empty($res['success']) && !empty($res['data']['entry']) && is_array($res['data']['entry'])) {
                $allOk = true;
                foreach ($chunk as $idx => $item) {
                    $respEntry = $res['data']['entry'][$idx] ?? [];
                    $statusCode = self::parseEntryStatus($respEntry);
                    if ($statusCode < 200 || $statusCode >= 300) {
                        $allOk = false;
                        break;
                    }
                }
                if ($allOk) {
                    foreach ($chunk as $item) {
                        $this->stateStore->clearEntryFailure($item['resource_type'], $item['local_key']);
                        $this->stateStore->savePayloadHash($item['resource_type'], $item['local_key'], $item['hash'], 'synced');
                        $updated++;
                    }
                    continue;
                }
            }

            // Transaction chunk rejected (400/409/422) or partial entry error:
            // isolate individually so valid records still update & persist hashes.
            foreach ($chunk as $item) {
                $endpoint = '/' . $item['fhir_type'] . '/' . $item['existing_id'];
                if (in_array($item['fhir_type'], self::PATCH_FALLBACK_TYPES, true)
                    && !empty($item['patch_ops']) && is_array($item['patch_ops'])
                ) {
                    $itemRes = $this->api->putWithPatchFallback($endpoint, $item['payload'], $item['patch_ops']);
                } else {
                    $itemRes = $this->api->put($endpoint, $item['payload']);
                }

                if (!empty($itemRes['success'])) {
                    $this->stateStore->clearEntryFailure($item['resource_type'], $item['local_key']);
                    $this->stateStore->savePayloadHash($item['resource_type'], $item['local_key'], $item['hash'], 'synced');
                    $updated++;
                } else {
                    $this->recordEntryFailure($item, $itemRes);
                    $failed++;
                }
            }
        }

        return ['updated' => $updated, 'failed' => $failed, 'skipped' => $skipped];
    }

    /**
     * Resolve EpisodeOfCare PATCH conflict (Rule Number: 10109 / 10110).
     *  - Skenario A: if remote EoC is already `finished`, mark synced (no cross-org mutation needed).
     *  - Skenario B/C: if remote EoC is still `active`, close conflicting active EoC(s) of the same
     *    type (own org or cross-org) with PATCH finished and retry our PATCH once.
     */
    private function tryResolveEpisodeOfCarePatchConflict(array $item, array &$lastRes): bool
    {
        $msg = SatuSehatClient::extractErrorMsg($lastRes);
        if (stripos($msg, '10109') === false && stripos($msg, '10110') === false
            && stripos($msg, 'found another EpisodeOfCare') === false) {
            return false;
        }

        $eocId = $item['existing_id'];
        $getRes = $this->api->get("/EpisodeOfCare/{$eocId}");
        if (empty($getRes['success']) || !is_array($getRes['data'] ?? null)) {
            return false;
        }
        $remote = $getRes['data'];
        $remoteStatus = (string) ($remote['status'] ?? '');
        if ($remoteStatus === 'finished') {
            $this->log->info("[BATCH-P2] EpisodeOfCare/{$eocId} already 'finished' remotely — marking hash synced without touching conflicting active EoC.");
            return true;
        }

        $patRef = (string) ($remote['patient']['reference'] ?? ($item['payload']['patient']['reference'] ?? ''));
        $patId = str_starts_with($patRef, 'Patient/') ? substr($patRef, 8) : '';
        $typeCode = (string) ($remote['type'][0]['coding'][0]['code'] ?? ($item['payload']['type'][0]['coding'][0]['code'] ?? ''));
        if ($patId === '' || $typeCode === '') {
            return false;
        }

        $closedAny = false;
        $listRes = $this->api->get("/EpisodeOfCare?patient={$patId}&status=active&_count=50");
        foreach ($listRes['data']['entry'] ?? [] as $entry) {
            $r = $entry['resource'] ?? [];
            $cid = (string) ($r['id'] ?? '');
            $cType = (string) ($r['type'][0]['coding'][0]['code'] ?? '');
            if ($cid === '' || $cid === $eocId || ($r['status'] ?? '') !== 'active' || $cType !== $typeCode) {
                continue;
            }
            $ops = self::buildCloseEpisodePatchOps($r);
            $remoteOrg = (string) ($r['managingOrganization']['reference'] ?? 'unknown');
            $cPatch = $this->api->patch("/EpisodeOfCare/{$cid}", $ops, null);
            if (!empty($cPatch['success'])) {
                $this->log->info("[BATCH-P2] Closed conflicting active EpisodeOfCare/{$cid} ({$remoteOrg}, type={$typeCode}) -> finished.");
                $closedAny = true;
            } else {
                $this->log->warning("[BATCH-P2] Failed closing conflicting EpisodeOfCare/{$cid} ({$remoteOrg}): " . SatuSehatClient::extractErrorMsg($cPatch));
                $lastRes = $cPatch;
            }
        }

        if (!$closedAny) {
            return false;
        }
        $retry = $this->api->patch("/EpisodeOfCare/{$eocId}", $item['patch_ops'], null);
        if (!empty($retry['success'])) {
            return true;
        }
        $lastRes = $retry;
        return false;
    }

    /**
     * Build JSON Patch operations to close a conflicting active EpisodeOfCare to `finished`.
     *
     * @return list<array<string,mixed>>
     */
    private static function buildCloseEpisodePatchOps(array $resource): array
    {
        $ops = [];
        if (!empty($resource['patient'])) {
            $ops[] = ['op' => 'replace', 'path' => '/patient', 'value' => $resource['patient']];
        }
        $ops[] = ['op' => 'replace', 'path' => '/status', 'value' => 'finished'];
        $periodStart = (string) ($resource['period']['start'] ?? '');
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
                // Keep status-only patch if period.start cannot be parsed
            }
        }
        return $ops;
    }

    private function recordEntryFailure(array $item, array $res): void
    {
        $code = (int) ($res['code'] ?? 0);
        $msg = SatuSehatClient::extractErrorMsg($res);

        if ($code === 403) {
            $state = 'permission_denied';
        } elseif ($code === 404 || str_contains($msg, '20007')) {
            $fhirType = (string) ($item['fhir_type'] ?? '');
            $existingId = (string) ($item['existing_id'] ?? '');
            $verdict = $this->verifyResourceExistence($fhirType, $existingId);
            if ($verdict === 'missing') {
                $state = 'not_found_confirmed';
            } else {
                // HTTP 200 (replication lag) or 0/429/5xx (uncertain) => transient backoff
                $state = 'not_found_transient';
            }
        } else {
            $cls = SatuSehatClient::classifyError($res);
            if (class_exists('FailurePolicy') && FailurePolicy::isTransientReason($msg)) {
                $state = 'transient_error';
            } elseif (!in_array($cls, ['invalid_code', 'failed_rule', 'privacy_error'], true)) {
                return;
            } else {
                $state = $cls;
            }
        }
        $this->stateStore->markEntryFailure(
            $item['resource_type'],
            $item['local_key'],
            $state,
            $msg
        );
    }

    /**
     * Verify whether a `Rule 20007` target actually exists remotely via GET.
     *
     * @return 'exists'|'missing'|'unknown'
     */
    private function verifyResourceExistence(string $fhirType, string $existingId): string
    {
        if ($fhirType === '' || $existingId === '') {
            return 'unknown';
        }
        $cacheKey = "{$fhirType}/{$existingId}";
        if (isset($this->verifiedNotFoundCache[$cacheKey])) {
            return $this->verifiedNotFoundCache[$cacheKey];
        }
        $getRes = $this->api->get("/{$cacheKey}");
        $getCode = (int) ($getRes['code'] ?? 0);
        if (!empty($getRes['success']) || $getCode === 200) {
            $verdict = 'exists';
        } elseif ($getCode === 404) {
            $verdict = 'missing';
        } else {
            $verdict = 'unknown';
        }
        $this->verifiedNotFoundCache[$cacheKey] = $verdict;
        return $verdict;
    }

    private static function parseEntryStatus(array $respEntry): int
    {
        $statusStr = (string) ($respEntry['response']['status'] ?? '');
        if (preg_match('/^\s*(\d{3})/', $statusStr, $m)) {
            return (int) $m[1];
        }
        return 0;
    }

    private static function genUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
