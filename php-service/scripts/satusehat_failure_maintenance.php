#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * satusehat_failure_maintenance.php — Weekly maintenance & digest tool for
 * `orchestrator_entry_failures` lifecycle management.
 *
 * Modes:
 *   --report                     Print summary by (error_class, resource_type, state) (default)
 *   --backfill-legacy            Classify existing rows safely (no immediate retry storm)
 *   --reset-transient-exhausted  Reset dead_letter rows that originated from transient glitches
 *   --dry-run                    Simulate without writing to SQLite
 */

define('BASE_DIR', dirname(__DIR__));
require_once BASE_DIR . '/lib/satusehat/Config.php';
require_once BASE_DIR . '/lib/satusehat/FailurePolicy.php';
require_once BASE_DIR . '/lib/satusehat/OrchestratorStateStore.php';

$opts = getopt('', ['report', 'backfill-legacy', 'reset-transient-exhausted', 'dry-run', 'db::']);
$dryRun = isset($opts['dry-run']);
$doBackfill = isset($opts['backfill-legacy']);
$doReset = isset($opts['reset-transient-exhausted']);
$doReport = isset($opts['report']) || (!$doBackfill && !$doReset);

$dbPath = (string) ($opts['db'] ?? '');
if ($dbPath === '') {
    $cfg = new SatuSehatConfig(BASE_DIR . '/.env');
    $dbPath = rtrim($cfg->logDir, '/') . '/satusehat_state.sqlite';
}
if (!file_exists($dbPath)) {
    fwrite(STDERR, "[ERROR] SQLite state DB not found: {$dbPath}\n");
    exit(1);
}

$pdo = new PDO('sqlite:' . $dbPath);
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('PRAGMA busy_timeout = 10000');
// Ensure schema evolution columns exist even if daemon hasn't restarted yet
new OrchestratorStateStore($pdo);

$ts = gmdate('Y-m-d H:i:s');
echo "=== SATUSEHAT Failure Maintenance ({$ts} UTC)" . ($dryRun ? ' [DRY-RUN]' : '') . " ===\n";
echo "DB: {$dbPath}\n";

if ($doBackfill) {
    $rows = $pdo->query("SELECT resource_type, local_key, state, reason, error_class, retry_count, next_retry_at FROM orchestrator_entry_failures")->fetchAll(PDO::FETCH_ASSOC);
    $stUpd = $pdo->prepare("UPDATE orchestrator_entry_failures SET error_class = ?, next_retry_at = ? WHERE resource_type = ? AND local_key = ?");
    $counts = ['transient' => 0, 'recoverable' => 0, 'dead_letter' => 0, 'skipped' => 0];
    foreach ($rows as $row) {
        if ($row['next_retry_at'] !== null && $row['next_retry_at'] !== '') {
            $counts['skipped']++;
            continue;
        }
        $policy = FailurePolicy::classify((string) $row['state'], (string) ($row['reason'] ?? ''));
        $cls = $policy['error_class'];
        if ($cls === FailurePolicy::CLASS_DEAD_LETTER) {
            $counts['dead_letter']++;
            continue;
        }
        // Stagger legacy rows over 24-168 hours so backfill doesn't trigger a burst
        $staggerHours = $cls === FailurePolicy::CLASS_TRANSIENT ? 24 : 168;
        $nextAt = gmdate('Y-m-d H:i:s', time() + ($staggerHours * 3600));
        if (!$dryRun) {
            $stUpd->execute([$cls, $nextAt, $row['resource_type'], $row['local_key']]);
        }
        $counts[$cls]++;
    }
    echo sprintf(
        "[BACKFILL] transient=%d recoverable=%d dead_letter=%d skipped_already_scheduled=%d\n",
        $counts['transient'], $counts['recoverable'], $counts['dead_letter'], $counts['skipped']
    );
}

if ($doReset) {
    $rows = $pdo->query("SELECT resource_type, local_key, state, reason FROM orchestrator_entry_failures WHERE error_class = 'dead_letter'")->fetchAll(PDO::FETCH_ASSOC);
    $stDel = $pdo->prepare("DELETE FROM orchestrator_entry_failures WHERE resource_type = ? AND local_key = ?");
    $resetCount = 0;
    foreach ($rows as $row) {
        if (FailurePolicy::isTransientExhaustedReason((string) $row['state'], (string) ($row['reason'] ?? ''))) {
            if (!$dryRun) {
                $stDel->execute([$row['resource_type'], $row['local_key']]);
            }
            $resetCount++;
        }
    }
    echo "[RESET-TRANSIENT-EXHAUSTED] matched={$resetCount}" . ($dryRun ? ' (not deleted, dry-run)' : ' deleted') . "\n";
}

if ($doReport) {
    $total = (int) $pdo->query("SELECT COUNT(*) FROM orchestrator_entry_failures")->fetchColumn();
    echo "Total rows: {$total}\n--- Breakdown by (error_class, resource_type, state) ---\n";
    $stmt = $pdo->query("
        SELECT error_class, resource_type, state, COUNT(*) AS cnt
        FROM orchestrator_entry_failures
        GROUP BY error_class, resource_type, state
        ORDER BY error_class ASC, cnt DESC
        LIMIT 30
    ");
    foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
        printf("  %-12s %-26s %-22s %d\n", $r['error_class'], $r['resource_type'], $r['state'], $r['cnt']);
    }

    $dueNow = (int) $pdo->query("
        SELECT COUNT(*) FROM orchestrator_entry_failures
        WHERE error_class != 'dead_letter' AND next_retry_at IS NOT NULL AND next_retry_at <= CURRENT_TIMESTAMP
    ")->fetchColumn();
    echo "Due for retry now: {$dueNow}\n";

    $confirmed404 = (int) $pdo->query("
        SELECT COUNT(*) FROM orchestrator_entry_failures WHERE state = 'not_found_confirmed'
    ")->fetchColumn();
    echo "Confirmed HTTP 404 (not_found_confirmed, manual review): {$confirmed404}\n";
}
