#!/usr/bin/env php
<?php
/**
 * SIMRS Khanza - iCare Auto Approval Service
 *
 * CLI script to automate BPJS iCare validation and approval for today's
 * outpatient (Ralan) registrations. Runs headlessly via cURL.
 *
 * Usage:
 *   php8.4 icare_approval.php                                    # Normal run
 *   php8.4 icare_approval.php --dry-run                          # DB query only, no API calls
 *   php8.4 icare_approval.php --verbose                          # Extra debug output
 *   php8.4 icare_approval.php --no-cache                         # Ignore cache, re-process all
 *   php8.4 icare_approval.php --limit=5                          # Limit DB rows processed
 *   php8.4 icare_approval.php --param=000000000 --dokter=000000  # Single-target test
 *   php8.4 icare_approval.php --help                             # Show help
 *
 * Cron example (every 30 minutes during work hours):
 *   *\/30 7-17 * * 1-6 cd /path/to/php-service && php8.4 icare_approval.php >> /dev/null 2>&1
 *
 * @author  malifnasrulloh (converted from Java by Antigravity)
 * @version 1.1.0
 */

declare(strict_types=1);

// ─── Bootstrap ─────────────────────────────────────────────────────────────
define('SERVICE_NAME', 'KhanzaICareAutoApprove');
define('SERVICE_VERSION', '1.1.0');
define('BASE_DIR', __DIR__);

if (php_sapi_name() !== 'cli') {
    http_response_code(403);
    exit('This script can only be run from the command line.');
}

// ─── Load libraries ───────────────────────────────────────────────────────
require_once BASE_DIR . '/lib/Logger.php';
require_once BASE_DIR . '/lib/icare/LZString.php';
require_once BASE_DIR . '/lib/icare/BPJSICareApi.php';
require_once BASE_DIR . '/lib/icare/HeadlessApproval.php';
require_once BASE_DIR . '/lib/icare/PatientCache.php';

// ─── CLI arguments ────────────────────────────────────────────────────────
$options = getopt('', ['help', 'dry-run', 'verbose', 'no-cache', 'param:', 'dokter:', 'limit:']);

if (isset($options['help'])) {
    $ver = SERVICE_VERSION;
    echo <<<HELP
    ╔══════════════════════════════════════════════════════════════╗
    ║  SIMRS Khanza - iCare Auto Approval Service                  ║
    ║  Version {$ver}                                              ║
    ╚══════════════════════════════════════════════════════════════╝

    Usage:
      php8.4 icare_approval.php [options]

    Options:
      --help            Show this help message
      --dry-run         Query DB only, skip API calls and approval
      --verbose         Enable debug-level logging
      --no-cache        Ignore daily cache, re-process all patients
      --limit=N         Process at most N patients from DB query
      --param=VALUE     Test a single No.Kartu/NIK directly (requires --dokter)
      --dokter=CODE     BPJS doctor code for --param single-target test

    Flow:
      1. Fetch today's non-cancelled Ralan patients (all payers, incl. Umum/IGD)
      2. For each patient (No. Kartu 13-digit preferred, runtime fallback to NIK 16-digit):
         a. POST to BPJS wsihs /api/rs/validate
         b. Decrypt response (AES-256-CBC + LZString)
         c. Run 4-step headless approval (GET -> cekVerifikasi3 -> approvalIC -> cekVerifikasi3)
      3. Cache successful approvals to avoid re-processing (failed entries retry next run)

    Environment:
      Copy .env.example to .env and set ICARE_USER_KEY (ICARE_CONS_ID / ICARE_SECRET_KEY
      fall back to MOBILEJKN_* if left empty).

    Cron (every 30 min, work hours):
      */30 7-17 * * 1-6 cd /path/to/php-service && php8.4 icare_approval.php

    HELP;
    exit(0);
}

$isDryRun   = isset($options['dry-run']);
$isVerbose  = isset($options['verbose']);
$noCache    = isset($options['no-cache']);
$testParam  = isset($options['param']) ? trim((string) $options['param']) : null;
$testDokter = isset($options['dokter']) ? trim((string) $options['dokter']) : null;
$limitOpt   = isset($options['limit']) ? (int) $options['limit'] : null;

if (($testParam !== null) !== ($testDokter !== null)) {
    fwrite(STDERR, "[ERROR] --param and --dokter must be provided together.\n");
    exit(1);
}
if ($testParam !== null && ($testParam === '' || $testDokter === '' || !ctype_digit($testDokter))) {
    fwrite(STDERR, "[ERROR] --param must be non-empty and --dokter must be a numeric BPJS doctor code.\n");
    exit(1);
}
if (isset($options['limit']) && ($limitOpt === null || $limitOpt <= 0)) {
    fwrite(STDERR, "[ERROR] --limit must be a positive integer.\n");
    exit(1);
}

// ─── Load .env ────────────────────────────────────────────────────────────
$envFile = BASE_DIR . '/.env';
if (!file_exists($envFile)) {
    fwrite(STDERR, "[FATAL] .env file not found. Copy .env.example to .env and configure it.\n");
    exit(1);
}
$env = parseEnvFile($envFile);

date_default_timezone_set($env['TIMEZONE'] ?? 'Asia/Jakarta');

// ─── Logger ───────────────────────────────────────────────────────────────
$logDir = $env['LOG_DIR'] ?? 'logs';
$logLevel = $isVerbose ? 'DEBUG' : strtoupper($env['LOG_LEVEL'] ?? 'INFO');
$log = new Logger($logDir, 'icare', $logLevel, $isVerbose);
$retentionDays = (int) ($env['LOG_RETENTION_DAYS'] ?? 30);
$log->cleanOldLogs($retentionDays);

// ─── File Locking (prevent overlapping cron runs) ─────────────────────────
$lockFile = sys_get_temp_dir() . '/icare_approval.lock';
$lockFp = @fopen($lockFile, 'c');
if ($lockFp === false) {
    $log->error("[LOCK] Cannot create lock file: {$lockFile}");
    exit(1);
}

if (!flock($lockFp, LOCK_EX | LOCK_NB)) {
    $existingPid = @file_get_contents($lockFile);
    if ($existingPid !== false) {
        $existingPid = trim($existingPid);
        if ($existingPid !== '' && function_exists('posix_kill') && posix_kill((int) $existingPid, 0)) {
            $log->warning("[LOCK] Another instance (PID {$existingPid}) is still running. Exiting.");
            fclose($lockFp);
            exit(0);
        }
        $log->warning("[LOCK] Stale lock found (PID {$existingPid} is dead). Taking over.");
    }
    flock($lockFp, LOCK_EX);
}

ftruncate($lockFp, 0);
fwrite($lockFp, (string) getmypid());
fflush($lockFp);

register_shutdown_function(function () use ($lockFp, $lockFile): void {
    if (is_resource($lockFp)) {
        @flock($lockFp, LOCK_UN);
        @fclose($lockFp);
    }
    @unlink($lockFile);
});

// ─── Resolve credentials & delays ─────────────────────────────────────────
$icareConsId    = trim($env['ICARE_CONS_ID'] ?? '') ?: trim($env['MOBILEJKN_CONS_ID'] ?? '');
$icareSecretKey = trim($env['ICARE_SECRET_KEY'] ?? '') ?: trim($env['MOBILEJKN_SECRET_KEY'] ?? '');
$icareUserKey   = trim($env['ICARE_USER_KEY'] ?? '');
$icareBaseUrl   = trim($env['ICARE_BASE_URL'] ?? '') ?: 'https://apijkn.bpjs-kesehatan.go.id/wsihs';

$delayMin = max(0, (int) ($env['ICARE_DELAY_MIN'] ?? 5));
$delayMax = max($delayMin, (int) ($env['ICARE_DELAY_MAX'] ?? 10));

// ─── Banner ───────────────────────────────────────────────────────────────
$isSingleTest = ($testParam !== null);
$modeLabel = $isDryRun ? 'DRY-RUN' : ($isSingleTest ? 'SINGLE-TEST' : 'PRODUCTION');
$log->info('══════════════════════════════════════════════════════════════');
$log->info('  SIMRS Khanza - iCare Auto Approval Service');
$log->info('  Version: ' . SERVICE_VERSION . ' | PHP ' . PHP_VERSION);
$log->info('  Timestamp: ' . date('Y-m-d H:i:s T'));
$log->info('  Mode: ' . $modeLabel . ($noCache ? ' | CACHE-DISABLED' : ''));
$log->info("  Delay: {$delayMin}-{$delayMax}s | Base URL: {$icareBaseUrl}");
$log->info('══════════════════════════════════════════════════════════════');

// ─── Validate config ──────────────────────────────────────────────────────
$missingApi = [];
if ($icareConsId === '')    $missingApi[] = 'ICARE_CONS_ID (or MOBILEJKN_CONS_ID)';
if ($icareSecretKey === '') $missingApi[] = 'ICARE_SECRET_KEY (or MOBILEJKN_SECRET_KEY)';
if ($icareUserKey === '')   $missingApi[] = 'ICARE_USER_KEY';

$missingDb = [];
if (!$isSingleTest) {
    foreach (['DB_HOST', 'DB_NAME', 'DB_USER'] as $dbKey) {
        if (empty($env[$dbKey])) $missingDb[] = $dbKey;
    }
}

if (!empty($missingDb)) {
    $log->error('Missing required DB env vars: ' . implode(', ', $missingDb));
    exit(1);
}
if (!empty($missingApi)) {
    if ($isDryRun) {
        $log->warning('Missing API env vars (ignored in --dry-run): ' . implode(', ', $missingApi));
    } else {
        $log->error('Missing required env vars: ' . implode(', ', $missingApi));
        exit(1);
    }
}

$api = new BPJSICareApi(
    $icareConsId,
    $icareSecretKey,
    $icareUserKey,
    $icareBaseUrl,
    $log
);
$browser = new HeadlessApproval($log, $log->getLogDir() . '/tmp');

// ─── Single-target test mode ──────────────────────────────────────────────
if ($isSingleTest) {
    $log->info("[TEST] Running isolated test for param={$testParam}, kodedokter={$testDokter}");
    $candidates = [['type' => strlen($testParam) === 16 ? 'NIK' : 'No.Kartu', 'value' => $testParam]];
    $outcome = processPatientFlow($api, $browser, null, $log, $candidates, $testDokter, 'TEST', true, $isDryRun);
    $log->info("[TEST] Outcome: {$outcome}");
    exit($outcome === 'failed' ? 2 : 0);
}

// ─── Database ─────────────────────────────────────────────────────────────
$log->info("[DB] Connecting to {$env['DB_HOST']}:{$env['DB_PORT']}/{$env['DB_NAME']}...");
try {
    $dsn = sprintf(
        'mysql:host=%s;port=%s;dbname=%s;charset=utf8mb4',
        $env['DB_HOST'],
        $env['DB_PORT'] ?? '3306',
        $env['DB_NAME']
    );
    $pdo = new PDO($dsn, $env['DB_USER'], $env['DB_PASS'] ?? '', [
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES   => false,
    ]);
    $log->info('[DB] Connected.');
} catch (PDOException $e) {
    $log->error('[DB] Connection failed: ' . $e->getMessage());
    exit(1);
}

// ─── Fetch patients ───────────────────────────────────────────────────────
$log->info('[QUERY] Fetching today\'s non-cancelled Ralan patients (all payers)...');
try {
    $stmt = $pdo->query("
        SELECT DISTINCT
            p.kd_dokter,
            p.no_rkm_medis,
            m.kd_dokter_bpjs,
            pasien.no_ktp AS nik,
            pasien.no_peserta AS no_kartu_bpjs
        FROM reg_periksa p
        LEFT JOIN maping_dokter_dpjpvclaim m ON p.kd_dokter = m.kd_dokter
        LEFT JOIN pasien ON p.no_rkm_medis = pasien.no_rkm_medis
        WHERE p.tgl_registrasi = CURDATE()
          AND p.status_lanjut = 'Ralan'
          AND p.stts != 'Batal'
        ORDER BY p.no_rkm_medis ASC
    ");
    $patients = $stmt->fetchAll();
} catch (PDOException $e) {
    $log->error('[QUERY] Failed: ' . $e->getMessage());
    exit(1);
}

if ($limitOpt !== null && count($patients) > $limitOpt) {
    $log->info("[QUERY] Limiting results from " . count($patients) . " to {$limitOpt} patient(s) (--limit).");
    $patients = array_slice($patients, 0, $limitOpt);
}

$totalPatients = count($patients);
if ($totalPatients === 0) {
    $log->info('[QUERY] No eligible Ralan patients found for today.');
    $log->info('[DONE] Nothing to process.');
    exit(0);
}
$log->info("[QUERY] Found {$totalPatients} unique patient-doctor pair(s).");

$cache = new PatientCache($log->getLogDir());
$cache->cleanOld($retentionDays);

// ─── Process each patient ─────────────────────────────────────────────────
$log->info('──────────────────────────────────────────────────────────────');

$successCount = 0;
$failCount    = 0;
$skippedCount = 0;

foreach ($patients as $idx => $patient) {
    $num          = $idx + 1;
    $noRkm        = trim((string) ($patient['no_rkm_medis'] ?? ''));
    $kdDokterBpjs = trim((string) ($patient['kd_dokter_bpjs'] ?? ''));
    $nik          = trim((string) ($patient['nik'] ?? ''));
    $noKartu      = trim((string) ($patient['no_kartu_bpjs'] ?? ''));

    $candidates = buildParamCandidates($noKartu, $nik);
    $candDesc = empty($candidates)
        ? 'NONE'
        : implode(' -> ', array_map(fn($c) => "{$c['type']}:{$c['value']}", $candidates));

    $log->info("[{$num}/{$totalPatients}] Patient: {$noRkm} | Dokter BPJS: {$kdDokterBpjs} | Candidates: {$candDesc}");

    if ($kdDokterBpjs === '' || !ctype_digit($kdDokterBpjs)) {
        $log->warning("  [SKIP] Invalid/missing BPJS doctor mapping for kd_dokter={$patient['kd_dokter']} (kd_dokter_bpjs='{$kdDokterBpjs}')");
        $failCount++;
        continue;
    }

    if (empty($candidates)) {
        $log->warning("  [SKIP] No valid No.Kartu (13 digit) or NIK (16 digit) for patient {$noRkm}");
        $failCount++;
        continue;
    }

    $outcome = processPatientFlow($api, $browser, $cache, $log, $candidates, $kdDokterBpjs, $noRkm, $noCache, $isDryRun);

    if ($outcome === 'success') {
        $successCount++;
    } elseif ($outcome === 'skipped') {
        $skippedCount++;
        continue;
    } else {
        $failCount++;
    }

    // Inter-patient delay only after actual network work and never after the last patient
    if (!$isDryRun && $idx < $totalPatients - 1 && $delayMax > 0) {
        $delay = rand($delayMin, $delayMax);
        $log->debug("  [DELAY] Sleeping {$delay}s before next patient...");
        sleep($delay);
    }
}

// ─── Summary ──────────────────────────────────────────────────────────────
$log->info('──────────────────────────────────────────────────────────────');
$cacheSummary = $cache->getSummary();
$log->info("[SUMMARY] Processed: {$totalPatients} | Success: {$successCount} | Failed: {$failCount} | Skipped/Cached: {$skippedCount}");
$log->info("[CACHE] Today's cache: {$cacheSummary['total']} entries ({$cacheSummary['success']} success, {$cacheSummary['failed']} failed)");
$log->info('[DONE] Finished at ' . date('Y-m-d H:i:s T'));
$log->info('══════════════════════════════════════════════════════════════');

$pdo = null;
exit($failCount > 0 ? 2 : 0);

// ═══════════════════════════════════════════════════════════════════════════
// Helper Functions
// ═══════════════════════════════════════════════════════════════════════════

/**
 * Build ordered identifier candidates: valid 13-digit BPJS card first, then 16-digit NIK.
 *
 * @return array<int, array{type: string, value: string}>
 */
function buildParamCandidates(string $noKartu, string $nik): array
{
    $candidates = [];
    if (preg_match('/^\d{13}$/', $noKartu)) {
        $candidates[] = ['type' => 'No.Kartu', 'value' => $noKartu];
    }
    if (preg_match('/^\d{16}$/', $nik)) {
        $candidates[] = ['type' => 'NIK', 'value' => $nik];
    }
    return $candidates;
}

/**
 * Execute cache check, /api/rs/validate (with candidate fallback), and HeadlessApproval.
 *
 * @param array<int, array{type: string, value: string}> $candidates
 * @return string 'success'|'failed'|'skipped'
 */
function processPatientFlow(
    BPJSICareApi $api,
    HeadlessApproval $browser,
    ?PatientCache $cache,
    Logger $log,
    array $candidates,
    string $kdDokterBpjs,
    string $noRkm,
    bool $noCache,
    bool $isDryRun
): string {
    if ($cache !== null && !$noCache) {
        foreach ($candidates as $cand) {
            if ($cache->isApproved($cand['value'], $kdDokterBpjs)) {
                $log->info("  [CACHE] Already approved today via {$cand['type']}={$cand['value']}, skipping.");
                return 'skipped';
            }
        }
    }

    if ($isDryRun) {
        $primary = $candidates[0];
        $log->info("  [DRY-RUN] Would process {$primary['type']}={$primary['value']}, dokter={$kdDokterBpjs}");
        return 'skipped';
    }

    $lastError = 'Validation failed';
    $validatedResult = null;
    $usedCandidate = $candidates[0];

    foreach ($candidates as $cIdx => $cand) {
        if ($cIdx > 0) {
            $log->info("  [API] Retrying with fallback {$cand['type']}={$cand['value']}...");
            sleep(rand(1, 2));
        } else {
            $log->info("  [API] Validating {$cand['type']}={$cand['value']} with BPJS wsihs...");
        }

        $res = $api->validate($cand['value'], (int) $kdDokterBpjs);
        if ($res['success']) {
            $validatedResult = $res;
            $usedCandidate = $cand;
            break;
        }

        $lastError = $res['message'];
        $log->warning("  [API] {$cand['type']} failed: {$lastError}");
    }

    if ($validatedResult === null) {
        $log->error("  [API] All identifier candidates failed: {$lastError}");
        if ($cache !== null) {
            $cache->mark($candidates[0]['value'], $kdDokterBpjs, 'failed', $lastError);
        }
        return 'failed';
    }

    $log->info("  [API] Validation OK ({$usedCandidate['type']}). URL: {$validatedResult['url']}");
    $log->info('  [BROWSER] Starting headless approval flow...');

    $approval = $browser->approve($validatedResult['url']);

    if ($approval['success']) {
        $log->info("  [SUCCESS] ✓ Patient {$noRkm} ({$usedCandidate['type']}={$usedCandidate['value']}) approved: {$approval['message']}");
        if ($cache !== null) {
            $cache->mark($usedCandidate['value'], $kdDokterBpjs, 'success', $approval['message']);
        }
        return 'success';
    }

    $log->error("  [FAILED] ✗ Patient {$noRkm} ({$usedCandidate['type']}={$usedCandidate['value']}): {$approval['message']}");
    if ($cache !== null) {
        $cache->mark($usedCandidate['value'], $kdDokterBpjs, 'failed', $approval['message']);
    }
    return 'failed';
}

/**
 * Parse a .env file into an associative array.
 */
function parseEnvFile(string $path): array
{
    $vars = [];
    foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
        $line = trim($line);
        if ($line === '' || str_starts_with($line, '#')) continue;
        if (!str_contains($line, '=')) continue;

        [$key, $value] = explode('=', $line, 2);
        $key = trim($key);
        $value = trim($value);
        if (preg_match('/^(["\'])(.*)\\1$/', $value, $m)) {
            $value = $m[2];
        }
        $vars[$key] = $value;
    }
    return $vars;
}
