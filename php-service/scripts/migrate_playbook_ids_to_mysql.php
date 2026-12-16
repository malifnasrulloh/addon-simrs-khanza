#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * One-time idempotent migration: copy all existing SATUSEHAT resource IDs
 * from SQLite `playbook_resource_ids` into the 12 per-resource `satu_sehat_*`
 * tables in MySQL `siknu`.
 *
 * Usage:
 *   php php-service/scripts/migrate_playbook_ids_to_mysql.php [--dry-run]
 */

require_once __DIR__ . '/../lib/Logger.php';
require_once __DIR__ . '/../lib/satusehat/Config.php';
require_once __DIR__ . '/../lib/satusehat/SatuSehatClient.php';
require_once __DIR__ . '/../lib/satusehat/Database.php';
require_once __DIR__ . '/../lib/satusehat/OrchestratorStateStore.php';

$dryRun = in_array('--dry-run', $argv, true);
$baseDir = dirname(__DIR__);
$cfg = new SatuSehatConfig($baseDir . '/.env');
$log = new Logger($cfg->logDir, 'migrate_playbook_ids', 'INFO', true);
$client = new SatuSehatClient($cfg, $log);
$db = new SatuSehatDatabase($cfg, $log, $client);

$sqlite = $db->getSqlite();
$mysql = $db->getMysql();

$rows = $sqlite->query("SELECT module_key, local_key, resource_type, satusehat_id FROM playbook_resource_ids")
    ->fetchAll(\PDO::FETCH_ASSOC);

echo sprintf("Loaded %d rows from SQLite playbook_resource_ids.\n", count($rows));

$byTable = [];
$skipped = [];
foreach ($rows as $row) {
    $rt = trim((string) ($row['resource_type'] ?? ''));
    $tbl = OrchestratorStateStore::RESOURCE_TABLE_MAP[$rt] ?? null;
    if ($tbl === null) {
        $skipped[$rt ?: '(empty)'] = ($skipped[$rt ?: '(empty)'] ?? 0) + 1;
        continue;
    }
    $byTable[$tbl][] = $row;
}

foreach ($byTable as $tbl => $items) {
    echo sprintf("  -> %-40s : %d rows\n", $tbl, count($items));
    if ($dryRun) {
        continue;
    }
    $st = $mysql->prepare("
        INSERT INTO {$tbl} (module_key, local_key, no_rawat, satusehat_id, updated_at)
        VALUES (?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE
          no_rawat = VALUES(no_rawat),
          satusehat_id = VALUES(satusehat_id),
          updated_at = NOW()
    ");
    foreach (array_chunk($items, 500) as $chunk) {
        $mysql->beginTransaction();
        foreach ($chunk as $item) {
            $noRawat = OrchestratorStateStore::extractNoRawat((string) $item['local_key']);
            $st->execute([
                $item['module_key'],
                $item['local_key'],
                $noRawat,
                trim((string) $item['satusehat_id']),
            ]);
        }
        $mysql->commit();
    }
}

echo "Skipped unmapped/meta types: " . json_encode($skipped) . "\n";

if (!$dryRun) {
    echo "Verifying MySQL row counts:\n";
    foreach (array_keys($byTable) as $tbl) {
        $cnt = (int) $mysql->query("SELECT COUNT(*) FROM {$tbl}")->fetchColumn();
        echo sprintf("  [OK] %-40s = %d rows\n", $tbl, $cnt);
    }
}
