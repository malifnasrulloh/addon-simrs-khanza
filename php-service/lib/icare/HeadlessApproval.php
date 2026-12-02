<?php

/**
 * HeadlessApproval - Simulate the iCare browser approval flow via cURL.
 *
 * Flow (matching mobile-faskes.bpjs-kesehatan.go.id BurpSuite capture):
 *  1. GET  decrypted URL          -> establish cookies & extract inline JS token_csrf / token_auth
 *  2. POST /IHS/cekVerifikasi3    -> decrypt AES-256-CBC response:
 *                                    - code 200: already approved (done)
 *                                    - code 401: needs informed consent approval
 *  3. POST /IHS/approvalIC        -> submit informed consent approval (expect decrypted code 200)
 *  4. POST /IHS/cekVerifikasi3    -> confirm approval (expect decrypted code 200)
 *
 * Uses a cookie jar file to maintain Laravel & F5 BIG-IP session state across requests.
 *
 * @author  malifnasrulloh (by Antigravity)
 */

declare(strict_types=1);

class HeadlessApproval
{
    private Logger $log;
    private string $cookieJar;
    private string $defaultOrigin = 'https://mobile-faskes.bpjs-kesehatan.go.id';
    private string $userAgent = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36';

    /** @var string|null Last response body for debugging */
    private ?string $lastBody = null;

    public function __construct(Logger $log, string $tempDir)
    {
        $this->log = $log;

        if (!str_starts_with($tempDir, '/')) {
            $tempDir = BASE_DIR . '/' . $tempDir;
        }
        if (!is_dir($tempDir) && !mkdir($tempDir, 0755, true)) {
            throw new \RuntimeException("Cannot create temp dir: {$tempDir}");
        }

        // Unique cookie jar per process to avoid collision
        $this->cookieJar = $tempDir . '/icare_cookies_' . getmypid() . '.txt';
    }

    /**
     * Run the full headless approval flow.
     *
     * @param string $icareUrl The decrypted iCare URL containing the session token
     * @return array ['success' => bool, 'message' => string]
     */
    public function approve(string $icareUrl): array
    {
        if (file_exists($this->cookieJar)) {
            @unlink($this->cookieJar);
        }

        try {
            $origin = $this->extractOrigin($icareUrl);

            // ── Step 1: GET the iCare URL to establish session & cookies ──
            $this->log->info("  [BROWSER] Step 1: GET {$icareUrl}");
            $response = $this->httpGet($icareUrl);

            if ($response['error']) {
                return ['success' => false, 'message' => 'GET failed: ' . $response['error']];
            }

            $this->lastBody = $response['body'];
            $this->log->info('  [BROWSER] Step 1 HTTP ' . $response['http_code'] . ' | Body length: ' . strlen($response['body']));

            if ($response['http_code'] >= 400) {
                $this->log->error('  [BROWSER] Step 1 error body: ' . substr($response['body'], 0, 1500));
                return ['success' => false, 'message' => 'GET returned HTTP ' . $response['http_code']];
            }

            $tokens = $this->extractJsTokens($response['body'], $icareUrl);
            $tokenCsrf = $tokens['token_csrf'];
            $tokenAuth = $tokens['token_auth'];

            $this->log->info("  [BROWSER] Step 1 Extracted token_csrf={$tokenCsrf} | token_auth={$tokenAuth}");

            if ($tokenAuth === '') {
                return ['success' => false, 'message' => 'token_auth empty (peserta belum terdaftar Mobile JKN)'];
            }
            if ($tokenCsrf === '') {
                $this->log->error('  [BROWSER] Step 1 token_csrf missing. HTML snippet: ' . substr($response['body'], 0, 1500));
                return ['success' => false, 'message' => 'Could not extract token_csrf from HTML'];
            }

            sleep(rand(1, 2));

            // ── Step 2: POST cekVerifikasi3 (initial verification) ──────
            $verifyUrl = $origin . '/IHS/cekVerifikasi3';
            $step2 = $this->postEncryptedEndpoint($verifyUrl, $origin, $icareUrl, $tokenCsrf, $tokenAuth, 'Step 2 (cekVerifikasi3)');
            if (!$step2['ok']) {
                return ['success' => false, 'message' => 'Step 2 cekVerifikasi3 failed: ' . $step2['message']];
            }

            if ($step2['code'] === 200) {
                return [
                    'success' => true,
                    'message' => 'Already verified / informed consent approved (cekVerifikasi3 code 200)',
                ];
            }

            if ($step2['code'] !== 401) {
                return [
                    'success' => false,
                    'message' => "Step 2 cekVerifikasi3 unexpected code {$step2['code']}: {$step2['message']}",
                ];
            }

            sleep(rand(1, 2));

            // ── Step 3: POST approvalIC (submit informed consent) ──────
            $approveUrl = $origin . '/IHS/approvalIC';
            $step3 = $this->postEncryptedEndpoint($approveUrl, $origin, $icareUrl, $tokenCsrf, $tokenAuth, 'Step 3 (approvalIC)');
            if (!$step3['ok']) {
                return ['success' => false, 'message' => 'Step 3 approvalIC failed: ' . $step3['message']];
            }

            if ($step3['code'] !== 200) {
                return [
                    'success' => false,
                    'message' => "Step 3 approvalIC rejected ({$step3['code']}): {$step3['message']}",
                ];
            }

            sleep(rand(1, 2));

            // ── Step 4: POST cekVerifikasi3 (confirm approval) ─────────
            $step4 = $this->postEncryptedEndpoint($verifyUrl, $origin, $icareUrl, $tokenCsrf, $tokenAuth, 'Step 4 (confirm cekVerifikasi3)');
            if (!$step4['ok']) {
                return ['success' => false, 'message' => 'Step 4 confirm cekVerifikasi3 failed: ' . $step4['message']];
            }

            if ($step4['code'] !== 200) {
                return [
                    'success' => false,
                    'message' => "Step 4 confirm cekVerifikasi3 returned {$step4['code']}: {$step4['message']}",
                ];
            }

            return [
                'success' => true,
                'message' => 'Approval flow completed and confirmed (code 200)',
            ];
        } catch (\Throwable $e) {
            return ['success' => false, 'message' => 'Exception: ' . $e->getMessage()];
        } finally {
            if (file_exists($this->cookieJar)) {
                @unlink($this->cookieJar);
            }
        }
    }

    /**
     * Extract inline JS tokens (const token_csrf / const token_auth) from HTML,
     * falling back to URL query parameter for token_auth if needed.
     *
     * @return array{token_csrf: string, token_auth: string}
     */
    public function extractJsTokens(string $html, string $icareUrl = ''): array
    {
        $tokenCsrf = '';
        $tokenAuth = '';

        if (preg_match('/\bconst\s+token_csrf\s*=\s*["\']([^"\']*)["\']/', $html, $m)) {
            $tokenCsrf = trim($m[1]);
        }

        if (preg_match('/\bconst\s+token_auth\s*=\s*["\']([^"\']*)["\']/', $html, $m)) {
            $tokenAuth = trim($m[1]);
        }

        if ($tokenAuth === '' && $icareUrl !== '') {
            $tokenAuth = $this->extractTokenFromUrl($icareUrl) ?? '';
        }

        return [
            'token_csrf' => $tokenCsrf,
            'token_auth' => $tokenAuth,
        ];
    }

    /**
     * Decrypt BPJS mobile-faskes AJAX response payload.
     * Mirrors JS decryptLocal(): AES-256-CBC with PKCS7 padding,
     * key = substr(token_auth, 0, 32), iv = substr(token_csrf, 0, 16).
     *
     * @throws \RuntimeException when base64, OpenSSL decrypt, or JSON decode fails
     */
    public function decryptLocal(string $encryptedBase64, string $tokenAuth, string $tokenCsrf): array
    {
        $key = substr($tokenAuth, 0, 32);
        $iv  = substr($tokenCsrf, 0, 16);

        if (strlen($key) < 32 || strlen($iv) < 16) {
            throw new \RuntimeException(sprintf(
                'Invalid AES key/iv length (key=%d, iv=%d)',
                strlen($key),
                strlen($iv)
            ));
        }

        $raw = base64_decode($encryptedBase64, true);
        if ($raw === false) {
            throw new \RuntimeException('Invalid base64 in encrypted response');
        }

        $plaintext = openssl_decrypt($raw, 'aes-256-cbc', $key, OPENSSL_RAW_DATA, $iv);
        if ($plaintext === false) {
            throw new \RuntimeException('AES-256-CBC decryption failed: ' . (openssl_error_string() ?: 'unknown error'));
        }

        $decoded = json_decode($plaintext, true);
        if (!is_array($decoded) || json_last_error() !== JSON_ERROR_NONE) {
            throw new \RuntimeException('Decrypted payload is not valid JSON: ' . json_last_error_msg());
        }

        return $decoded;
    }

    /**
     * Post to an encrypted /IHS/* endpoint, log full encrypted + decrypted flow,
     * and normalize metaData status.
     *
     * @return array{ok: bool, code: int, message: string, data: ?array}
     */
    private function postEncryptedEndpoint(
        string $url,
        string $origin,
        string $referer,
        string $tokenCsrf,
        string $tokenAuth,
        string $stepLabel
    ): array {
        $payload = [
            '_token' => $tokenCsrf,
            'token'  => $tokenAuth,
        ];

        $this->log->info("  [BROWSER] {$stepLabel}: POST {$url}");
        $response = $this->httpPost($url, $payload, $origin, $referer);

        if ($response['error']) {
            return ['ok' => false, 'code' => 0, 'message' => 'cURL error: ' . $response['error'], 'data' => null];
        }

        $this->lastBody = $response['body'];
        $this->log->info("  [BROWSER] {$stepLabel} HTTP {$response['http_code']} | Raw: {$response['body']}");

        if ($response['http_code'] >= 400) {
            return ['ok' => false, 'code' => $response['http_code'], 'message' => "HTTP {$response['http_code']}", 'data' => null];
        }

        $outer = json_decode($response['body'], true);
        if (!is_array($outer) || empty($outer['response']) || !is_string($outer['response'])) {
            return ['ok' => false, 'code' => 0, 'message' => 'Missing encrypted response field in JSON', 'data' => null];
        }

        try {
            $decrypted = $this->decryptLocal($outer['response'], $tokenAuth, $tokenCsrf);
        } catch (\Throwable $e) {
            return ['ok' => false, 'code' => 0, 'message' => 'Decrypt failed: ' . $e->getMessage(), 'data' => null];
        }

        $decryptedJson = json_encode($decrypted, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->log->info("  [BROWSER] {$stepLabel} Decrypted: {$decryptedJson}");

        $meta = $decrypted['metaData'] ?? $decrypted['metadata'] ?? null;
        if (!is_array($meta) || !isset($meta['code'])) {
            return ['ok' => false, 'code' => 0, 'message' => 'Missing metaData.code in decrypted payload', 'data' => $decrypted];
        }

        return [
            'ok'      => true,
            'code'    => (int) $meta['code'],
            'message' => (string) ($meta['message'] ?? ''),
            'data'    => $decrypted,
        ];
    }

    /**
     * Extract scheme://host[:port] from URL.
     */
    private function extractOrigin(string $url): string
    {
        $parsed = parse_url($url);
        if (empty($parsed['scheme']) || empty($parsed['host'])) {
            return $this->defaultOrigin;
        }
        $port = isset($parsed['port']) ? ':' . $parsed['port'] : '';
        return $parsed['scheme'] . '://' . $parsed['host'] . $port;
    }

    /**
     * Extract token from iCare URL query string.
     */
    private function extractTokenFromUrl(string $url): ?string
    {
        $parsed = parse_url($url);
        if (!isset($parsed['query'])) {
            return null;
        }

        parse_str($parsed['query'], $params);
        return isset($params['token']) ? trim((string) $params['token']) : null;
    }

    /**
     * HTTP GET with cookie jar session.
     */
    private function httpGet(string $url): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING       => '',
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => $this->userAgent,
            CURLOPT_HTTPHEADER     => [
                'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
                'Accept-Language: en-US,en;q=0.9,id;q=0.8',
                'Upgrade-Insecure-Requests: 1',
                'Sec-Fetch-Site: none',
                'Sec-Fetch-Mode: navigate',
                'Sec-Fetch-User: ?1',
                'Sec-Fetch-Dest: document',
            ],
        ]);

        $body     = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch) ?: null;

        return ['body' => is_string($body) ? $body : '', 'http_code' => $httpCode, 'error' => $error];
    }

    /**
     * HTTP POST with cookie jar session (form-urlencoded XHR).
     */
    private function httpPost(string $url, array $data, string $origin, string $referer): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL            => $url,
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => http_build_query($data),
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_TIMEOUT        => 30,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_ENCODING       => '',
            CURLOPT_COOKIEJAR      => $this->cookieJar,
            CURLOPT_COOKIEFILE     => $this->cookieJar,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_USERAGENT      => $this->userAgent,
            CURLOPT_HTTPHEADER     => [
                'Content-Type: application/x-www-form-urlencoded; charset=UTF-8',
                'Accept: */*',
                'Accept-Language: en-US,en;q=0.9,id;q=0.8',
                'Origin: ' . $origin,
                'Referer: ' . $referer,
                'X-Requested-With: XMLHttpRequest',
                'Sec-Fetch-Site: same-origin',
                'Sec-Fetch-Mode: cors',
                'Sec-Fetch-Dest: empty',
            ],
        ]);

        $body     = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error    = curl_error($ch) ?: null;

        return ['body' => is_string($body) ? $body : '', 'http_code' => $httpCode, 'error' => $error];
    }

    /**
     * Get the last response body (for debugging).
     */
    public function getLastBody(): ?string
    {
        return $this->lastBody;
    }
}
