#!/usr/bin/env php
<?php
/**
 * SIMRS Khanza — SATUSEHAT Unified Hybrid Bundle Orchestrator Daemon
 *
 * Replaces 25+ overlapping per-resource cron jobs with a single coordinated
 * daemon featuring:
 *  - Global adaptive token-bucket rate limiter (SatuSehatClient)
 *  - Jalur A: Visit-centric FHIR `Bundle (type: transaction)` with urn:uuid wiring
 *             and OperationOutcome partial-failure isolation
 *  - Jalur B: Delta-hash gate + `Bundle (type: batch)` for PHASE 2 updates
 *
 * Usage:
 *   php satusehat_orchestrator.php                       # Run continuous daemon
 *   php satusehat_orchestrator.php --once                # Single pass then exit
 *   php satusehat_orchestrator.php --dry-run --once      # Build & hash-check only (no API POST)
 *   php satusehat_orchestrator.php --limit=50 --once     # Process max 50 visits
 *   php satusehat_orchestrator.php --date-from=2026-12-01 --date-to=2026-12-12 --once
 */

declare(strict_types=1);

define('SERVICE_NAME', 'KhanzaSatuSehatOrchestrator');
define('SERVICE_VERSION', '1.0.0');
define('BASE_DIR', __DIR__);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

$options = getopt('', [
    'help',
    'dry-run',
    'once',
    'verbose',
    'date-from:',
    'date-to:',
    'limit:',
    'sleep:',
    'max-cycles:',
]);

if (isset($options['help'])) {
    $ver = SERVICE_VERSION;
    echo <<<HELP
    SIMRS Khanza - SATUSEHAT Hybrid Bundle Orchestrator v{$ver}

    Usage:
      php satusehat_orchestrator.php [options]

    Options:
      --help                  Show this help message
      --dry-run               Build Bundles & evaluate delta-hashes without HTTP POST/PATCH
      --once                  Run one complete scan pass then exit
      --verbose               Force DEBUG log level to terminal
      --date-from=YYYY-MM-DD  Override SATUSEHAT_DATE_FROM
      --date-to=YYYY-MM-DD    Override SATUSEHAT_DATE_TO
      --limit=N               Stop after N visits (0 = unlimited)
      --sleep=N               Seconds to sleep between daemon passes (default: 60)
      --max-cycles=N          Clean self-exit after N passes for systemd restart (default: 20)

    HELP;
    exit(0);
}

$isDryRun   = isset($options['dry-run']);
$isOnce     = isset($options['once']);
$isVerbose  = isset($options['verbose']);
$visitLimit = isset($options['limit']) ? max(0, (int) $options['limit']) : 0;
$sleepSec   = isset($options['sleep']) ? max(5, (int) $options['sleep']) : 60;
$maxCycles  = isset($options['max-cycles']) ? max(1, (int) $options['max-cycles']) : 20;

require_once BASE_DIR . '/lib/Logger.php';
require_once BASE_DIR . '/lib/satusehat/Config.php';
require_once BASE_DIR . '/lib/satusehat/SatuSehatClient.php';
require_once BASE_DIR . '/lib/satusehat/Database.php';
require_once BASE_DIR . '/lib/satusehat/PayloadBuilder.php';
require_once BASE_DIR . '/lib/satusehat/DateTimeUtil.php';
require_once BASE_DIR . '/lib/satusehat/NumberUtil.php';
require_once BASE_DIR . '/lib/satusehat/ServiceTypeTerminology.php';
require_once BASE_DIR . '/lib/satusehat/AllergyDictionary.php';
require_once BASE_DIR . '/lib/satusehat/ObservationTTVDictionary.php';
require_once BASE_DIR . '/lib/satusehat/EpisodeOfCareType.php';
require_once BASE_DIR . '/lib/satusehat/BatchCursor.php';
require_once BASE_DIR . '/lib/satusehat/FailurePolicy.php';
require_once BASE_DIR . '/lib/satusehat/OrchestratorStateStore.php';
require_once BASE_DIR . '/lib/satusehat/BundleReferenceRegistry.php';
require_once BASE_DIR . '/lib/satusehat/VisitBundleBuilder.php';
require_once BASE_DIR . '/lib/satusehat/VisitResourceAdapter.php';
require_once BASE_DIR . '/lib/satusehat/BundleTransactionExecutor.php';
require_once BASE_DIR . '/lib/satusehat/Phase2BatchDispatcher.php';
require_once BASE_DIR . '/lib/satusehat/modules/PlaybookModuleInterface.php';
require_once BASE_DIR . '/lib/satusehat/modules/PlaybookHelper.php';
require_once BASE_DIR . '/lib/satusehat/modules/IgdTriaseModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/AnamnesisAndFunctionalModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/NutritionAndAdimeModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/PharmacyExtendedModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/OperasiAndAnestesiModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/ResumeMedisModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/RujukanAndKontrolModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/SmpkDeathModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/EdukasiModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/KiaPerinatalModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/SpecialistAndHaisModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/ClinicalConsentModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/PerioperativeAndMonitoringModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/SpecialistAssessmentsModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/InpatientFlowModule.php';
require_once BASE_DIR . '/lib/satusehat/modules/ClaimBpjsModule.php';

try {
    $config = new SatuSehatConfig(BASE_DIR . '/.env');
    if (!defined('SATUSEHAT_PLAYBOOK_ORG_ID') && $config->orgId !== '') {
        define('SATUSEHAT_PLAYBOOK_ORG_ID', $config->orgId);
    }
} catch (\RuntimeException $e) {
    fwrite(STDERR, "[FATAL] Configuration error: {$e->getMessage()}\n");
    exit(1);
}

@ini_set('memory_limit', $config->memoryLimit ?: '1024M');

$logLevel = $isVerbose ? 'DEBUG' : $config->logLevel;
$log = new Logger($config->logDir, 'satusehat_orchestrator', $logLevel, $isVerbose);
$log->cleanOldLogs($config->logRetentionDays);

$client = new SatuSehatClient($config, $log);

try {
    $db = new SatuSehatDatabase($config, $log, $client);
} catch (\PDOException $e) {
    $log->error('[DB] Connection failed: ' . $e->getMessage());
    exit(1);
}

$stateStore = new OrchestratorStateStore($db->getSqlite(), $db->getMysql());
$bundleBuilder = new VisitBundleBuilder();

// Graceful shutdown handling for systemd SIGTERM/SIGINT
$shouldStop = false;
if (function_exists('pcntl_async_signals')) {
    pcntl_async_signals(true);
    $sigHandler = static function (int $sig) use (&$shouldStop, $log): void {
        $log->info("[ORCHESTRATOR] Signal {$sig} received — finishing active item before exit.");
        $shouldStop = true;
    };
    pcntl_signal(SIGTERM, $sigHandler);
    pcntl_signal(SIGINT, $sigHandler);
}

$softMemBytes = 768 * 1024 * 1024;
$cycle = 0;

$log->info('══════════════════════════════════════════════════════════════');
$log->info('  SIMRS Khanza — SATUSEHAT Hybrid Bundle Orchestrator v' . SERVICE_VERSION);
$log->info('  Mode: ' . ($isDryRun ? 'DRY-RUN' : 'LIVE') . ($isOnce ? ' (once)' : ' (daemon)'));
$log->info('  BatchSize: ' . $config->batchSize . ' | P2BundleSize: ' . $config->bundleBatchSize . ' | MaxRPS: ' . ($config->maxRps > 0 ? $config->maxRps : 'uncapped'));
$log->info('══════════════════════════════════════════════════════════════');

while (!$shouldStop) {
    $cycle++;
    $db->ensureMysqlConnected();

    // Resolve date window each cycle so lookback days roll cleanly past midnight
    if (isset($options['date-from']) || isset($options['date-to'])) {
        $dateFrom = (string) ($options['date-from'] ?? $config->dateFrom);
        $dateTo   = (string) ($options['date-to'] ?? $config->dateTo);
    } elseif ($config->lookbackDays > 0) {
        $dateTo   = date('Y-m-d', strtotime('-1 day'));
        $dateFrom = date('Y-m-d', strtotime('-' . $config->lookbackDays . ' days'));
    } else {
        $dateFrom = $config->dateFrom;
        $dateTo   = $config->dateTo;
    }

    $modules = [];
    $pharmacyModule = null;
    if ($config->playbookModulesEnabled) {
        $pharmacyModule = new PharmacyExtendedModule($db->getMysql(), $db, $stateStore, $config->orgId);
        $modules = [
            new IgdTriaseModule($db->getMysql(), $db, $config, $stateStore),
            new AnamnesisAndFunctionalModule($db->getMysql(), $db, $stateStore),
            new NutritionAndAdimeModule($db->getMysql(), $db, $stateStore),
            $pharmacyModule,
            new OperasiAndAnestesiModule($db->getMysql(), $db, $config, $stateStore),
            new RujukanAndKontrolModule($db->getMysql(), $db, $config, $stateStore),
            new SmpkDeathModule($db->getMysql(), $db, $config, $stateStore),
            new EdukasiModule($db->getMysql(), $db, $stateStore),
            new KiaPerinatalModule($db->getMysql(), $db, $stateStore),
            new SpecialistAndHaisModule($db->getMysql(), $db, $stateStore),
            new PerioperativeAndMonitoringModule($db->getMysql(), $db, $config, $stateStore),
            new SpecialistAssessmentsModule($db->getMysql(), $db, $stateStore),
            new InpatientFlowModule($db->getMysql(), $db, $stateStore, $config->orgId),
        ];
        if ($config->consentModuleEnabled) {
            $modules[] = new ClinicalConsentModule($db->getMysql(), $config, $stateStore);
        }
        if ($config->claimModuleEnabled) {
            $modules[] = new ClaimBpjsModule($db->getMysql(), $config, $stateStore);
        }
    }

    $adapter    = new VisitResourceAdapter($db->getMysql(), $db, $config, $log, $stateStore, $modules);
    $txExecutor = new BundleTransactionExecutor($client, $db->getMysql(), $stateStore, $log, $config->orgId, $config->txChunkSize);
    $p2Batch    = new Phase2BatchDispatcher($client, $stateStore, $log, $config->bundleBatchSize);

    $passStart = microtime(true);
    $visitsProcessed = 0;
    $txSentTotal     = 0;
    $txIsolatedTotal = 0;
    $txNetUnknown    = 0;
    $p2UpdatedTotal  = 0;
    $p2FailedTotal   = 0;

    $processWindow = static function (string $winLabel, string $winFrom, string $winTo) use (
        $cycle,
        $db,
        $config,
        $log,
        $bundleBuilder,
        $adapter,
        $txExecutor,
        $p2Batch,
        $isDryRun,
        $visitLimit,
        $softMemBytes,
        &$shouldStop,
        &$visitsProcessed,
        &$txSentTotal,
        &$txIsolatedTotal,
        &$txNetUnknown,
        &$p2UpdatedTotal,
        &$p2FailedTotal
    ): void {
        if ($shouldStop || ($visitLimit > 0 && $visitsProcessed >= $visitLimit)) {
            return;
        }

        $cursor = new SatuSehatBatchCursor(
            $db,
            'fetchPendingVisitsForOrchestrator',
            [$winFrom, $winTo],
            $config->batchSize,
            $log,
            "orchestrator_{$winLabel}"
        );

        $log->info("[CYCLE {$cycle}][{$winLabel}] Scanning visits {$winFrom}..{$winTo}");

        foreach ($cursor->batches() as $batch) {
            $db->ensureMysqlConnected();

            foreach ($batch as $visitRow) {
                if ($shouldStop) {
                    break 2;
                }
                if ($visitLimit > 0 && $visitsProcessed >= $visitLimit) {
                    break 2;
                }

                $noRawat = (string) ($visitRow['no_rawat'] ?? '');
                $visitsProcessed++;

                $built = $bundleBuilder->buildForVisit($visitRow, $adapter);

                // Ensure Encounter dischargeDisposition is pushed BEFORE posting an SMPK Death Certificate (Rule 10021)
                $encounterFlushedEarly = false;
                if (VisitResourceAdapter::requiresEncounterDischargeFlush($built)) {
                    foreach ($built['update_items'] ?? [] as $uItem) {
                        if (($uItem['resource_type'] ?? '') === 'Encounter') {
                            $p2Batch->enqueueIfChanged($uItem);
                        }
                    }
                    $earlyFlush = $p2Batch->flush($isDryRun);
                    $p2UpdatedTotal += $earlyFlush['updated'];
                    $p2FailedTotal  += $earlyFlush['failed'];
                    $encounterFlushedEarly = true;
                }

                // Jalur A: Create transaction Bundle
                if (!empty($built['bundle']['entry'])) {
                    $txRes = $txExecutor->execute($noRawat, $built, $isDryRun);
                    $txSentTotal     += $txRes['sent'];
                    $txIsolatedTotal += $txRes['isolated'];
                    if (!empty($txRes['network_unknown'])) {
                        $txNetUnknown++;
                    }
                }

                // Jalur B: Phase 2 delta-hash + batch queue
                foreach ($built['update_items'] ?? [] as $uItem) {
                    if ($encounterFlushedEarly && ($uItem['resource_type'] ?? '') === 'Encounter') {
                        continue;
                    }
                    $p2Batch->enqueueIfChanged($uItem);
                }

                $flushRes = $p2Batch->flushIfReady($isDryRun);
                $p2UpdatedTotal += $flushRes['updated'];
                $p2FailedTotal  += $flushRes['failed'];
            }

            $cursor->tick();

            if (memory_get_usage(true) >= $softMemBytes) {
                $log->warning('[ORCHESTRATOR] Soft memory ceiling reached (' . round(memory_get_usage(true) / 1048576, 1) . ' MB) — flushing & exiting cleanly for systemd restart.');
                $shouldStop = true;
                break;
            }
        }
    };

    // Pass A: prioritize recent visits before historical backfill when window is broader
    if ($config->priorityRecentDays > 0) {
        $today = date('Y-m-d');
        $recentStart = date('Y-m-d', strtotime('-' . $config->priorityRecentDays . ' days'));
        $passAFrom = ($dateFrom !== '' && $dateFrom > $recentStart) ? $dateFrom : $recentStart;
        $passATo   = ($dateTo !== '' && $dateTo < $today) ? $dateTo : $today;
        if ($passAFrom <= $passATo && ($passAFrom !== $dateFrom || $passATo !== $dateTo)) {
            $processWindow('PASS-A:RECENT', $passAFrom, $passATo);
        }
    }

    // Pass B: full configured window backfill / ongoing sync
    $processWindow('PASS-B:BACKFILL', $dateFrom, $dateTo);

    // Flush remaining Phase 2 items
    $finalP2 = $p2Batch->flush($isDryRun);
    $p2UpdatedTotal += $finalP2['updated'];
    $p2FailedTotal  += $finalP2['failed'];
    $p2SkippedTotal  = $p2Batch->getSkippedCount();

    // Non-visit SIRS 2026 Pharmacy Stock/Need survey metrics (periodic / monthly deduped)
    if ($pharmacyModule !== null && $config->pharmacySurveyIntervalHours > 0) {
        try {
            $lastRun = (int) ($stateStore->getModuleResourceId('pharmacy_survey_meta', 'last_run_ts') ?? '0');
            if ((time() - $lastRun) >= ($config->pharmacySurveyIntervalHours * 3600)) {
                $pracNiks = $db->getMysql()->query("SELECT no_ktp FROM pegawai WHERE CHAR_LENGTH(TRIM(no_ktp)) = 16 LIMIT 5")->fetchAll(\PDO::FETCH_COLUMN);
                $defaultPrac = '';
                foreach ($pracNiks as $nk) {
                    $pid = $db->getIhsPractitioner((string) $nk);
                    if ($pid !== null && trim($pid) !== '' && trim($pid) !== '-') {
                        $defaultPrac = trim($pid);
                        break;
                    }
                }
                if ($defaultPrac !== '') {
                    $surveys = $pharmacyModule->collectPharmacySurveyPayloads($defaultPrac);
                    $survSent = 0;
                    foreach ($surveys as $sv) {
                        $lk = $sv['local_key'];
                        if ($stateStore->getModuleResourceId('pharmacy_survey', $lk) !== null) {
                            continue;
                        }
                        if ($isDryRun) {
                            $survSent++;
                            continue;
                        }
                        $resSv = $client->post('/Observation', $sv['payload']);
                        if (!empty($resSv['success']) && !empty($resSv['data']['id'])) {
                            $stateStore->saveModuleResourceId('pharmacy_survey', $lk, 'Observation', (string) $resSv['data']['id']);
                            $survSent++;
                        }
                    }
                    if (!$isDryRun) {
                        $stateStore->saveModuleResourceId('pharmacy_survey_meta', 'last_run_ts', 'Meta', (string) time());
                    }
                    $log->info("[PHARMACY SURVEY] Processed " . count($surveys) . " metrics ({$survSent} " . ($isDryRun ? 'would send' : 'sent') . ")");
                }
            }
        } catch (\Throwable $e) {
            $log->warning('[PHARMACY SURVEY] ' . $e->getMessage());
        }
    }

    $stateStore->checkpointWal();

    $elapsed = round(microtime(true) - $passStart, 2);
    $memMb   = round(memory_get_usage(true) / 1048576, 1);
    $effRps  = $client->getEffectiveMaxRps();

    $log->info(
        "[CYCLE {$cycle} SUMMARY] Time={$elapsed}s | Visits={$visitsProcessed} | "
        . "TxSent={$txSentTotal} TxIsolated={$txIsolatedTotal} NetUnknown={$txNetUnknown} | "
        . "P2Updated={$p2UpdatedTotal} P2Skipped={$p2SkippedTotal} P2Failed={$p2FailedTotal} | "
        . "EffRPS={$effRps} | Mem={$memMb}MB"
    );

    if ($isOnce || $shouldStop || $cycle >= $maxCycles) {
        if (!$isOnce && $cycle >= $maxCycles) {
            $log->info("[ORCHESTRATOR] Max cycles ({$maxCycles}) reached — clean exit for systemd restart.");
        }
        break;
    }

    // Interruptible idle sleep
    for ($s = 0; $s < $sleepSec && !$shouldStop; $s++) {
        sleep(1);
    }
}

$log->info('[ORCHESTRATOR] Shutdown complete.');
exit(0);
