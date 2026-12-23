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

    public const RESOURCE_TABLE_MAP = [
        'Consent'                  => 'satu_sehat_consent',
        'Device'                   => 'satu_sehat_device',
        'DeviceUseStatement'       => 'satu_sehat_deviceusestatement',
        'MedicationAdministration' => 'satu_sehat_medicationadministration',
        'MedicationStatement'      => 'satu_sehat_medicationstatement_playbook',
        'Observation'              => 'satu_sehat_observation_playbook',
        'RiskAssessment'           => 'satu_sehat_riskassessment',
        'Goal'                     => 'satu_sehat_goal',
        'Procedure'                => 'satu_sehat_procedure_playbook',
        'ServiceRequest'           => 'satu_sehat_servicerequest_playbook',
        'Composition'              => 'satu_sehat_composition_playbook',
        'RelatedPerson'            => 'satu_sehat_relatedperson',
    ];

    private \PDO $sqlite;
    private ?\PDO $mysql;

    public function __construct(\PDO $sqlite, ?\PDO $mysql = null)
    {
        $this->sqlite = $sqlite;
        $this->mysql = $mysql;
        $this->initSchema();
    }

    public static function extractNoRawat(string $localKey): string
    {
        if (preg_match('#^(\d{4}/\d{2}/\d{2}/\d+)#', trim($localKey), $m)) {
            return $m[1];
        }
        $parts = explode('|', $localKey, 2);
        return strlen($parts[0]) <= 25 ? $parts[0] : '';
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
                error_class   TEXT NOT NULL DEFAULT 'dead_letter',
                retry_count   INTEGER NOT NULL DEFAULT 0,
                next_retry_at DATETIME NULL,
                updated_at    DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (resource_type, local_key)
            )"
        );

        // Idempotent schema evolution for existing SQLite databases
        $existingCols = [];
        foreach ($this->sqlite->query('PRAGMA table_info(orchestrator_entry_failures)')->fetchAll(\PDO::FETCH_ASSOC) as $col) {
            $existingCols[(string) ($col['name'] ?? '')] = true;
        }
        if (!isset($existingCols['error_class'])) {
            $this->sqlite->exec("ALTER TABLE orchestrator_entry_failures ADD COLUMN error_class TEXT NOT NULL DEFAULT 'dead_letter'");
        }
        if (!isset($existingCols['retry_count'])) {
            $this->sqlite->exec("ALTER TABLE orchestrator_entry_failures ADD COLUMN retry_count INTEGER NOT NULL DEFAULT 0");
        }
        if (!isset($existingCols['next_retry_at'])) {
            $this->sqlite->exec("ALTER TABLE orchestrator_entry_failures ADD COLUMN next_retry_at DATETIME NULL");
        }
        $this->sqlite->exec("CREATE INDEX IF NOT EXISTS idx_oef_retry ON orchestrator_entry_failures (error_class, next_retry_at)");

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
        if (class_exists('FailurePolicy')) {
            $prevStmt = $this->sqlite->prepare(
                "SELECT retry_count FROM orchestrator_entry_failures WHERE resource_type = ? AND local_key = ? LIMIT 1"
            );
            $prevStmt->execute([$resourceType, $localKey]);
            $prevRetries = (int) ($prevStmt->fetchColumn() ?: 0);
            $next = FailurePolicy::computeNextRetry($state, $reason, $prevRetries);
            $this->recordFailure(
                $resourceType,
                $localKey,
                $state,
                $reason,
                $next['error_class'],
                $next['next_retry_at'],
                $next['retry_count']
            );
            return;
        }

        $this->recordFailure($resourceType, $localKey, $state, $reason, 'dead_letter', null, 0);
    }

    public function recordFailure(
        string $resourceType,
        string $localKey,
        string $state,
        string $reason,
        string $errorClass,
        ?string $nextRetryAt,
        int $retryCount
    ): void {
        $stmt = $this->sqlite->prepare(
            "INSERT INTO orchestrator_entry_failures (resource_type, local_key, state, reason, error_class, retry_count, next_retry_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(resource_type, local_key) DO UPDATE SET
               state         = excluded.state,
               reason        = excluded.reason,
               error_class   = excluded.error_class,
               retry_count   = excluded.retry_count,
               next_retry_at = excluded.next_retry_at,
               updated_at    = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$resourceType, $localKey, $state, substr($reason, 0, 500), $errorClass, $retryCount, $nextRetryAt]);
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
            "SELECT state, error_class, next_retry_at FROM orchestrator_entry_failures WHERE resource_type = ? AND local_key = ? LIMIT 1"
        );
        $stmt->execute([$resourceType, $localKey]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return false;
        }
        $state = (string) ($row['state'] ?? '');
        $errorClass = (string) ($row['error_class'] ?? 'dead_letter');
        $nextRetryAt = $row['next_retry_at'] ?? null;

        if ($errorClass === 'dead_letter') {
            return in_array($state, self::BLOCKED_STATES, true) || $state === 'not_found_confirmed';
        }
        if (is_string($nextRetryAt) && $nextRetryAt !== '') {
            $ts = strtotime($nextRetryAt . ' UTC');
            if ($ts !== false && $ts > time()) {
                return true;
            }
            return false;
        }
        return in_array($state, self::BLOCKED_STATES, true);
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

    public function getModuleResourceId(string $moduleKey, string $localKey, ?string $resourceType = null): ?string
    {
        $stmt = $this->sqlite->prepare(
            "SELECT satusehat_id FROM playbook_resource_ids WHERE module_key = ? AND local_key = ? LIMIT 1"
        );
        $stmt->execute([$moduleKey, $localKey]);
        $val = $stmt->fetchColumn();
        if ($val !== false && $val !== null && $val !== '') {
            return (string) $val;
        }

        if ($resourceType !== null && $this->mysql !== null && isset(self::RESOURCE_TABLE_MAP[$resourceType])) {
            $table = self::RESOURCE_TABLE_MAP[$resourceType];
            try {
                $stMy = $this->mysql->prepare(
                    "SELECT satusehat_id FROM {$table} WHERE module_key = ? AND local_key = ? LIMIT 1"
                );
                $stMy->execute([$moduleKey, $localKey]);
                $myVal = $stMy->fetchColumn();
                if ($myVal !== false && $myVal !== null && $myVal !== '') {
                    $cleanId = trim((string) $myVal);
                    $this->saveSqliteModuleResourceId($moduleKey, $localKey, $resourceType, $cleanId);
                    return $cleanId;
                }
            } catch (\Throwable $e) {
                // Keep non-fatal fallback if MySQL table not yet migrated in a unit test
            }
        }
        return null;
    }

    public function saveModuleResourceId(
        string $moduleKey,
        string $localKey,
        string $resourceType,
        string $satusehatId
    ): void {
        $cleanId = trim($satusehatId);
        if ($cleanId === '') {
            return;
        }
        $this->saveSqliteModuleResourceId($moduleKey, $localKey, $resourceType, $cleanId);

        if ($this->mysql !== null && isset(self::RESOURCE_TABLE_MAP[$resourceType])) {
            $table = self::RESOURCE_TABLE_MAP[$resourceType];
            $noRawat = self::extractNoRawat($localKey);
            try {
                $driver = $this->mysql->getAttribute(\PDO::ATTR_DRIVER_NAME);
                if ($driver === 'sqlite') {
                    $sql = "INSERT INTO {$table} (module_key, local_key, no_rawat, satusehat_id, updated_at)
                            VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
                            ON CONFLICT(module_key, local_key) DO UPDATE SET
                              no_rawat     = excluded.no_rawat,
                              satusehat_id = excluded.satusehat_id,
                              updated_at   = CURRENT_TIMESTAMP";
                    $this->mysql->prepare($sql)->execute([$moduleKey, $localKey, $noRawat, $cleanId]);
                } else {
                    $sql = "INSERT INTO {$table} (module_key, local_key, no_rawat, satusehat_id, updated_at)
                            VALUES (?, ?, ?, ?, NOW())
                            ON DUPLICATE KEY UPDATE
                              no_rawat     = VALUES(no_rawat),
                              satusehat_id = VALUES(satusehat_id),
                              updated_at   = NOW()";
                    $this->mysql->prepare($sql)->execute([$moduleKey, $localKey, $noRawat, $cleanId]);
                }
            } catch (\Throwable $e) {
                // Do not crash orchestration if a target table has not been provisioned yet
            }
        }
    }

    private function saveSqliteModuleResourceId(
        string $moduleKey,
        string $localKey,
        string $resourceType,
        string $cleanId
    ): void {
        $stmt = $this->sqlite->prepare(
            "INSERT INTO playbook_resource_ids (module_key, local_key, resource_type, satusehat_id, updated_at)
             VALUES (?, ?, ?, ?, CURRENT_TIMESTAMP)
             ON CONFLICT(module_key, local_key) DO UPDATE SET
               resource_type = excluded.resource_type,
               satusehat_id  = excluded.satusehat_id,
               updated_at    = CURRENT_TIMESTAMP"
        );
        $stmt->execute([$moduleKey, $localKey, $resourceType, $cleanId]);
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
