<?php

declare(strict_types=1);

/**
 * OrchestratorStateStore — SQLite state tracking for the Hybrid Bundle Orchestrator.
 *
 * Stores:
 *  - resource_payload_hash : canonical sha256 hashes per (resource_type, local_key)
 *                            for zero-HTTP delta skipping on PHASE 2 updates.
 *  - orchestrator_entry_failures : terminal/isolated per-entry failures
 *                            (failed_rule, invalid_code, permission_denied, not_found)
 *                            so one bad entry does not stall a visit Bundle.
 *  - visit_sync_state : per-visit status (NETWORK_UNKNOWN, PARTIAL_ERROR, DONE).
 */
class OrchestratorStateStore
{
    private const BLOCKED_STATES = [
        'failed_rule',
        'invalid_code',
        'permission_denied',
        'not_found',
        'privacy_error',
        'duplicate_remote',
    ];

    private \PDO $sqlite;

    public function __construct(\PDO $sqlite)
    {
        $this->sqlite = $sqlite;
        $this->initSchema();
    }

    private function initSchema(): void
    {
        $this->sqlite->exec(
            "CREATE TABLE IF NOT EXISTS resource_payload_hash (
                resource_type TEXT NOT NULL,
                local_key     TEXT NOT NULL,
                payload_hash  TEXT NOT NULL,
                status        TEXT NOT NULL DEFAULT 'synced',
                updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (resource_type, local_key)
            )"
        );

        $this->sqlite->exec(
            "CREATE TABLE IF NOT EXISTS orchestrator_entry_failures (
                resource_type TEXT NOT NULL,
                local_key     TEXT NOT NULL,
                state         TEXT NOT NULL,
                reason        TEXT,
                updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (resource_type, local_key)
            )"
        );

        $this->sqlite->exec(
            "CREATE TABLE IF NOT EXISTS visit_sync_state (
                no_rawat   TEXT PRIMARY KEY,
                status     TEXT NOT NULL,
                detail     TEXT,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )"
        );

        $this->sqlite->exec(
            "CREATE TABLE IF NOT EXISTS playbook_resource_ids (
                module_key    TEXT NOT NULL,
                local_key     TEXT NOT NULL,
                resource_type TEXT NOT NULL,
                satusehat_id  TEXT NOT NULL,
                updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (module_key, local_key)
            )"
        );
    }

    /**
     * Compute a deterministic SHA-256 hash of a FHIR payload array.
     * Associative maps are sorted recursively by key while indexed lists
     * preserve element order.
     */
    public static function canonicalHash(array $payload): string
    {
        $normalized = self::sortRecursive($payload);
        $json = json_encode($normalized, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return hash('sha256', $json === false ? '' : $json);
    }

    private static function sortRecursive(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map([self::class, 'sortRecursive'], $value);
        }
        ksort($value);
        foreach ($value as $k => $v) {
            $value[$k] = self::sortRecursive($v);
        }
        return $value;
    }

    public function getPayloadHash(string $resourceType, string $localKey): ?string
    {
        $stmt = $this->sqlite->prepare(
            "SELECT payload_hash FROM resource_payload_hash WHERE resource_type = ? AND local_key = ? LIMIT 1"
        );
        $stmt->execute([$resourceType, $localKey]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : (string) $val;
    }

    public function savePayloadHash(string $resourceType, string $localKey, string $sha256, string $status = 'synced'): void
    {
        $stmt = $this->sqlite->prepare(
            "INSERT INTO resource_payload_hash (resource_type, local_key, payload_hash, status, updated_at)
             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(resource_type, local_key) DO UPDATE SET
               payload_hash = excluded.payload_hash,
               status       = excluded.status,
               updated_at   = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$resourceType, $localKey, $sha256, $status]);
    }

    public function markEntryFailure(string $resourceType, string $localKey, string $state, string $reason = ''): void
    {
        $stmt = $this->sqlite->prepare(
            "INSERT INTO orchestrator_entry_failures (resource_type, local_key, state, reason, updated_at)
             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(resource_type, local_key) DO UPDATE SET
               state      = excluded.state,
               reason     = excluded.reason,
               updated_at = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$resourceType, $localKey, $state, substr($reason, 0, 500)]);
    }

    public function clearEntryFailure(string $resourceType, string $localKey): void
    {
        $stmt = $this->sqlite->prepare(
            "DELETE FROM orchestrator_entry_failures WHERE resource_type = ? AND local_key = ?"
        );
        $stmt->execute([$resourceType, $localKey]);
    }

    public function isEntryBlocked(string $resourceType, string $localKey): bool
    {
        $stmt = $this->sqlite->prepare(
            "SELECT state FROM orchestrator_entry_failures WHERE resource_type = ? AND local_key = ? LIMIT 1"
        );
        $stmt->execute([$resourceType, $localKey]);
        $state = $stmt->fetchColumn();
        return is_string($state) && in_array($state, self::BLOCKED_STATES, true);
    }

    public function markVisitStatus(string $noRawat, string $status, ?string $detail = null): void
    {
        $stmt = $this->sqlite->prepare(
            "INSERT INTO visit_sync_state (no_rawat, status, detail, updated_at)
             VALUES (?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(no_rawat) DO UPDATE SET
               status     = excluded.status,
               detail     = excluded.detail,
               updated_at = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$noRawat, $status, $detail !== null ? substr($detail, 0, 500) : null]);
    }

    public function getVisitStatus(string $noRawat): ?string
    {
        $stmt = $this->sqlite->prepare(
            "SELECT status FROM visit_sync_state WHERE no_rawat = ? LIMIT 1"
        );
        $stmt->execute([$noRawat]);
        $val = $stmt->fetchColumn();
        return $val === false ? null : (string) $val;
    }

    public function getModuleResourceId(string $moduleKey, string $localKey): ?string
    {
        $stmt = $this->sqlite->prepare(
            "SELECT satusehat_id FROM playbook_resource_ids WHERE module_key = ? AND local_key = ? LIMIT 1"
        );
        $stmt->execute([$moduleKey, $localKey]);
        $val = $stmt->fetchColumn();
        return ($val === false || $val === null || $val === '') ? null : (string) $val;
    }

    public function saveModuleResourceId(
        string $moduleKey,
        string $localKey,
        string $resourceType,
        string $satusehatId
    ): void {
        if (trim($satusehatId) === '') {
            return;
        }
        $stmt = $this->sqlite->prepare(
            "INSERT INTO playbook_resource_ids (module_key, local_key, resource_type, satusehat_id, updated_at)
             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(module_key, local_key) DO UPDATE SET
               resource_type = excluded.resource_type,
               satusehat_id  = excluded.satusehat_id,
               updated_at    = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$moduleKey, $localKey, $resourceType, trim($satusehatId)]);
    }

    public function checkpointWal(): void
    {
        try {
            $this->sqlite->exec("PRAGMA wal_checkpoint(TRUNCATE);");
        } catch (\Throwable $e) {
            // Non-fatal
        }
    }
}
