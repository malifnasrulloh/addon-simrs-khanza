<?php

/**
 * Config - Environment configuration loader for Satu Sehat Service.
 *
 * @author malifnasrulloh (converted from Java by Antigravity)
 */

declare(strict_types=1);

class SatuSehatConfig
{
    private array $env;

    // ─── Satu Sehat Credentials ─────────────────────────────────────────────
    public readonly string $orgId;
    public readonly string $clientId;
    public readonly string $secretKey;
    public readonly string $authUrl;
    public readonly string $baseUrl;
    public readonly int    $tokenTimeout;
    public readonly int    $delayMs;
    public readonly int    $lookbackDays;
    public readonly string $dateFrom;
    public readonly string $dateTo;
    public readonly int    $batchSize;
    public readonly string $memoryLimit;
    public readonly bool   $verbosePayload;
    public readonly string $immunizationExpirationMode;
    public readonly int    $immunizationFallbackMonths;
    /**
     * TLS peer verification for SATUSEHAT API calls. Env: SATUSEHAT_VERIFY_TLS
     * (default 'false' — legacy CLI behavior). The panel opts in via its own
     * .env.example (SATUSEHAT_VERIFY_TLS=true).
     */
    public readonly bool   $verifyTls;

    // ─── Database ──────────────────────────────────────────────────────────
    public readonly string $dbHost;
    public readonly int    $dbPort;
    public readonly string $dbName;
    public readonly string $dbUser;
    public readonly string $dbPass;

    // ─── Logging ───────────────────────────────────────────────────────────
    public readonly string $logDir;
    public readonly string $logLevel;
    public readonly int    $logRetentionDays;
    public readonly string $timezone;
    public readonly string $jwtSecret;
    /**
     * Directory for the shared SATUSEHAT state SQLite database. Defaults to
     * $logDir, but can be pointed at a LOCAL fast path via
     * SATUSEHAT_STATE_DIR — if $logDir lives on a network mount (NFS/SMB),
     * SQLite's WAL locking misbehaves and every parallel service starts
     * throwing "SQLSTATE[HY000] ... database is locked".
     */
    public readonly string $stateDir;

    // ─── Performance / Pagination ─────────────────────────────────────────
    /**
     * Keyset (seekset) pagination for fetchPending* queries. When true the
     * OFFSET pagination is replaced by index-aligned keyset cursors —
     * O(N) instead of O(N^2) on large windows. Set 'false' to restore the
     * legacy OFFSET path (rollback switch). Env: SATUSEHAT_KEYSET_PAGINATION
     */
    public readonly bool $keysetPagination;
    /**
     * Inter-request delay mode: 'adaptive' (default — start at 0 ms, apply
     * exponential backoff on HTTP 429, decay on success) or 'fixed' (legacy:
     * constant SATUSEHAT_DELAY_MS sleep before every request).
     * Env: SATUSEHAT_DELAY_MODE
     */
    public readonly string $delayMode;
    /**
     * Optional token-bucket pacing ceiling (requests per second) for adaptive
     * mode. 0.0 disables fixed RPS capping (legacy adaptive behavior).
     * Env: SATUSEHAT_MAX_RPS
     */
    public readonly float $maxRps;
    /**
     * Maximum entries packed into a single PHASE 2 Bundle (type: batch).
     * Env: SATUSEHAT_BUNDLE_BATCH_SIZE
     */
    public readonly int $bundleBatchSize;
    /**
     * Maximum entries packed into a single Jalur A Bundle (type: transaction).
     * Env: SATUSEHAT_TX_CHUNK_SIZE
     */
    public readonly int $txChunkSize;
    /**
     * SQLite durability guarantee. 'NORMAL' (recommended; WAL mode keeps
     * crash-durability of committed transactions, much faster for the shared
     * state DB) or 'FULL' for maximum-power-loss safety.
     * Env: SATUSEHAT_SQLITE_SYNC
     */
    public readonly string $sqliteSync;
    public readonly bool   $playbookModulesEnabled;
    public readonly bool   $claimModuleEnabled;
    public readonly bool   $consentModuleEnabled;
    public readonly int    $pharmacySurveyIntervalHours;
    public readonly int    $priorityRecentDays;

    // ─── Webhook Credentials ─────────────────────────────────────────────────
    public readonly string $webhookUser;
    public readonly string $webhookPassword;

    // ─── PACS / Orthanc & DICOM Converter ────────────────────────────────────────
    public readonly string $orthancUrl;
    public readonly int    $orthancPort;
    public readonly string $orthancUser;
    public readonly string $orthancPass;
    public readonly string $dicomConverterUrl;
    public readonly int    $dicomConverterPort;
    public readonly string $dicomRouterAe;
    public readonly string $simrsWebappsUrl;

    /**
     * @param string $envPath       .env file path; pass '' when $envOverrides
     *                              carries the full variable set (no file IO).
     * @param array  $envOverrides  extra variables merged ON TOP of the file
     *                              (if given). Used by consumers that resolve
     *                              credentials from multiple sources.
     */
    public function __construct(string $envPath, array $envOverrides = [])
    {
        if ($envPath !== '' && !file_exists($envPath)) {
            throw new \RuntimeException(".env file not found at: {$envPath}");
        }

        $this->env = $envOverrides;
        if ($envPath !== '') {
            $this->env = array_merge(self::parseEnvFile($envPath), $envOverrides);
        }

        $this->timezone = $this->get('TIMEZONE', 'Asia/Jakarta');
        date_default_timezone_set($this->timezone);

        $this->dbHost = $this->require('DB_HOST');
        $this->dbPort = (int) $this->get('DB_PORT', '3306');
        $this->dbName = $this->require('DB_NAME');
        $this->dbUser = $this->require('DB_USER');
        $this->dbPass = $this->get('DB_PASS', '');

        $this->webhookUser     = $this->get('WEBHOOK_USER', 'user_webhook_rs');
        $this->webhookPassword = $this->get('WEBHOOK_PASSWORD', 'password_webhook_rs');

        $this->orthancUrl         = $this->get('ORTHANC_URL', 'http://localhost');
        $this->orthancPort        = (int) $this->get('ORTHANC_PORT', '8042');
        $this->orthancUser        = $this->get('ORTHANC_USER', 'admin');
        $this->orthancPass        = $this->get('ORTHANC_PASS', 'password');
        $this->dicomConverterUrl  = $this->get('DICOM_CONVERTER_URL', 'http://localhost');
        $this->dicomConverterPort = (int) $this->get('DICOM_CONVERTER_PORT', '8080');
        $this->dicomRouterAe      = $this->get('DICOM_ROUTER_AE', 'DCMROUTER');
        $this->simrsWebappsUrl    = rtrim($this->get('SIMRS_WEBAPPS_URL', 'http://localhost/webapps'), '/');

        $this->orgId        = $this->require('SATUSEHAT_ORG_ID');

        $this->clientId     = $this->require('SATUSEHAT_CLIENT_ID');

        $this->secretKey    = $this->require('SATUSEHAT_SECRET_KEY');
        $this->authUrl      = rtrim($this->require('SATUSEHAT_AUTH_URL'), '/');
        $this->baseUrl      = rtrim($this->require('SATUSEHAT_BASE_URL'), '/');
        
        $this->tokenTimeout = (int) $this->get('SATUSEHAT_TOKEN_TIMEOUT', '3000');
        $this->delayMs      = (int) $this->get('SATUSEHAT_DELAY_MS', '500');
        $this->lookbackDays = (int) $this->get('SATUSEHAT_LOOKBACK_DAYS', '0');
        $this->dateFrom     = $this->get('SATUSEHAT_DATE_FROM', date('Y-m-d'));
        $this->dateTo       = $this->get('SATUSEHAT_DATE_TO', date('Y-m-d'));
        $this->batchSize      = (int) $this->get('SATUSEHAT_BATCH_SIZE', '500');
        $this->memoryLimit    = $this->get('SATUSEHAT_MEMORY_LIMIT', '512M');
        $this->verbosePayload = $this->get('SATUSEHAT_VERBOSE_PAYLOAD', 'false') === 'true';
        $this->verifyTls      = $this->get('SATUSEHAT_VERIFY_TLS', 'false') === 'true';
        $this->immunizationExpirationMode   = strtolower($this->get('SATUSEHAT_IMMUNIZATION_EXPIRATION_MODE', 'fallback'));
        $this->immunizationFallbackMonths  = (int) $this->get('SATUSEHAT_IMMUNIZATION_FALLBACK_MONTHS', '12');

        $logDir = $this->get('LOG_DIR', 'logs');
        if (!str_starts_with($logDir, '/')) {
            $logDir = (defined('BASE_DIR') ? BASE_DIR : dirname(__DIR__, 2)) . '/' . $logDir;
        }
        $this->logDir           = $logDir;
        $this->logLevel         = strtoupper($this->get('LOG_LEVEL', 'INFO'));
        $this->logRetentionDays = (int) $this->get('LOG_RETENTION_DAYS', '30');
        $this->jwtSecret        = $this->get('JWT_SECRET', 'simrs-khanza-secret-super-secure-key');

        $stateDir = $this->get('SATUSEHAT_STATE_DIR', '');
        if ($stateDir === '') {
            $stateDir = $this->logDir;
        } elseif (!str_starts_with($stateDir, '/')) {
            $stateDir = (defined('BASE_DIR') ? BASE_DIR : dirname(__DIR__, 2)) . '/' . $stateDir;
        }
        $this->stateDir = $stateDir;

        $this->keysetPagination = $this->get('SATUSEHAT_KEYSET_PAGINATION', 'true') === 'true';
        $this->delayMode        = strtolower($this->get('SATUSEHAT_DELAY_MODE', 'adaptive'));
        $this->maxRps           = max(0.0, (float) $this->get('SATUSEHAT_MAX_RPS', '0'));
        $this->bundleBatchSize  = max(1, min(100, (int) $this->get('SATUSEHAT_BUNDLE_BATCH_SIZE', '25')));
        $this->txChunkSize      = max(1, min(200, (int) $this->get('SATUSEHAT_TX_CHUNK_SIZE', '100')));
        $this->sqliteSync       = strtoupper($this->get('SATUSEHAT_SQLITE_SYNC', 'NORMAL'));
        $this->playbookModulesEnabled = $this->get('SATUSEHAT_PLAYBOOK_MODULES_ENABLED', 'true') !== 'false';
        $this->claimModuleEnabled     = $this->get('SATUSEHAT_ENABLE_CLAIM_MODULE', 'false') === 'true';
        $this->consentModuleEnabled   = $this->get('SATUSEHAT_ENABLE_CONSENT_MODULE', 'false') === 'true';
        $this->pharmacySurveyIntervalHours = max(0, (int) $this->get('SATUSEHAT_PHARMACY_SURVEY_INTERVAL_HOURS', '24'));
        $this->priorityRecentDays          = max(0, (int) $this->get('SATUSEHAT_PRIORITY_RECENT_DAYS', '7'));
    }

    private function get(string $key, string $default = ''): string
    {
        return (string) ($this->env[$key] ?? $default);
    }

    private function require(string $key): string
    {
        $val = $this->env[$key] ?? '';
        if ($val === '' && !in_array($key, ['DB_PASS'], true)) {
            throw new \RuntimeException("Required environment variable '{$key}' is missing or empty in .env");
        }
        return $val;
    }

    public static function parseEnvFile(string $path): array
    {
        $vars = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) continue;
            if (!str_contains($line, '=')) continue;

            [$key, $value] = explode('=', $line, 2);
            $key   = trim($key);
            $value = trim($value);
            if (preg_match('/^(["\'])(.*)\\1$/', $value, $m)) {
                $value = $m[2];
            }
            $vars[$key] = $value;
        }
        return $vars;
    }
}
