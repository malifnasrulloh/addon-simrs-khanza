<?php
/**
 * QueueProcessor — Core orchestrator for Mobile JKN queue sync.
 *
 * Exact port of Java ANTROL-ROBOT.JAVA logic:
 *  1. Send unsent JKN bookings (/antrean/add)
 *  2. Process cancellations (/antrean/batal + taskid=99)
 *  3. Process JKN task chain (3→4→5→farmasi→6→7) using local DB state only
 *  4. Process missing on-site BPJ patients (/antrean/add + task chain)
 *
 * Key design: NO overthinking. Match Java robot exactly:
 *  - Local DB state (referensi_mobilejkn_bpjs_taskid) is the ONLY authority
 *  - Robot inference uses exact Java random ranges + two simple gates
 *  - No BPJS cache gates, no working hours validation, no statistical analysis
 *
 * @author malifnasrulloh (ported from Java by Antigravity)
 */
declare(strict_types=1);

require_once __DIR__ . '/RobotInference.php';
require_once __DIR__ . '/PayloadBuilder.php';

class QueueProcessor
{
    private MobileJknDatabase $db;
    private BpjsAntreanClient $api;
    private MobileJknConfig   $config;
    private Logger            $log;

    private int $successCount = 0;
    private int $failCount    = 0;
    private int $skipCount    = 0;

    /** @var array<string, true> Dedup: no_rawat => true for farmasi sent this cycle */
    private array $farmasiSent = [];

    /** @var array<string, array<string, true>> Track tasks sent this cycle: no_rawat => [taskId => true] (Fix #8) */
    private array $sentThisCycle = [];

    /** @var array<string, array<int, array>> Cached BPJS queue list per date from GET /antrean/pendaftaran/tanggal/{tanggal} */
    private array $bpjsDateCache = [];

    /** @var array<string, array{time: int, reason: string}> In-memory throttle for recurring BPJS /antrean/add rejections */
    private array $failedAddThrottle = [];

    /** @var array<string, true> Cache no_rawat of cancelled patients not registered on BPJS (clean skip) */
    private array $unregisteredCancelled = [];

    /** @var array<string, int> Throttle retries for failed booking reconciliation: nobooking => unix timestamp */
    private array $failedReconcileThrottle = [];

    public function __construct(MobileJknDatabase $db, BpjsAntreanClient $api, MobileJknConfig $config, Logger $log)
    {
        $this->db     = $db;
        $this->api    = $api;
        $this->config = $config;
        $this->log    = $log;
    }

    /**
     * Run all processing blocks for configured lookback period. Returns stats.
     * @return array{success: int, fail: int, skip: int}
     */
    public function run(): array
    {
        return $this->runDateRange($this->config->lookbackDate(), $this->config->todayDate());
    }

    /**
     * Run processing blocks for today only (near-realtime execution).
     * @return array{success: int, fail: int, skip: int}
     */
    public function runLiveToday(): array
    {
        $today = $this->config->todayDate();
        return $this->runDateRange($today, $today);
    }

    /**
     * Run processing blocks for past dates (historical catch-up lookback).
     * @return array{success: int, fail: int, skip: int}
     */
    public function runCatchUpLookback(): array
    {
        $lookback = $this->config->lookbackDate();
        $yesterday = date('Y-m-d', strtotime('-1 day'));
        if ($lookback > $yesterday) {
            $lookback = $yesterday;
        }
        return $this->runDateRange($lookback, $yesterday);
    }

    /**
     * Run all processing blocks for a specified date range.
     * @return array{success: int, fail: int, skip: int}
     */
    public function runDateRange(string $dateFrom, string $dateTo): array
    {
        $this->successCount  = 0;
        $this->failCount     = 0;
        $this->skipCount     = 0;
        $this->farmasiSent   = [];
        $this->sentThisCycle = [];
        $this->bpjsDateCache = [];

        // Block 1: Add unsent JKN bookings
        $this->processNewJknBookings($dateFrom, $dateTo);

        // Block 2: Cancellations
        $this->processCancellations($dateFrom, $dateTo);

        // Reconcile any falsely 'Gagal' rows that already have active bookings on BPJS
        $this->reconcileFailedBookings($dateFrom, $dateTo);

        // Block 3: JKN task chain (statuskirim='Sudah')
        $this->processJknTasks($dateFrom, $dateTo);

        // Block 4: Missing on-site patients
        $this->processMissingOnsitePatients($dateFrom, $dateTo);

        // Block 5: Unsent SEP recovery (safety net from ANTROL-ROBOT.JAVA)
        $this->processUnsentSepPatients($dateFrom, $dateTo);

        return [
            'success' => $this->successCount,
            'fail'    => $this->failCount,
            'skip'    => $this->skipCount,
        ];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 1: Add new JKN queue entries
    // Java ANTROL-ROBOT.JAVA lines 73–146
    // ═══════════════════════════════════════════════════════════════════════

    private function processNewJknBookings(string $dateFrom, string $dateTo): void
    {
        $this->log->info("──────────────────────────────────────────────────────────────");
        $this->log->info("[BLOCK 1] Adding JKN queue entries (statuskirim=Belum)...");

        try {
            $bookings = $this->db->fetchUnsentJknBookings($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 1] DB query failed: " . $e->getMessage());
            $this->failCount++;
            return;
        }

        if (empty($bookings)) {
            $this->log->info("[BLOCK 1] No unsent JKN bookings found.");
            return;
        }
        $this->log->info("[BLOCK 1] Found " . count($bookings) . " unsent booking(s).");

        // Fetch existing BPJS queue registrations for dates in range via GET /antrean/pendaftaran/tanggal/{tanggal}
        $existingBpjsBookings = [];
        $uniqueDates = array_unique(array_column($bookings, 'tanggalperiksa'));
        foreach ($uniqueDates as $tgl) {
            $list = $this->getBpjsBookingsForDate($tgl);
            foreach ($list as $item) {
                $kb = (string) ($item['kodebooking'] ?? '');
                if (!empty($kb)) {
                    $existingBpjsBookings[$kb] = true;
                }
            }
        }

        foreach ($bookings as $b) {
            $nb = $b['nobooking'];

            // Check via GET /antrean/pendaftaran/tanggal list first (by exact kodebooking)
            if (isset($existingBpjsBookings[$nb])) {
                try {
                    $this->db->markBookingAsSent($nb);
                    $this->log->info("[BLOCK 1] {$nb}: auto-synced statuskirim=Sudah (found in BPJS /antrean/pendaftaran/tanggal list)");
                    $this->successCount++;
                    continue;
                } catch (\PDOException $e) {
                    $this->log->error("[BLOCK 1] DB update failed for {$nb}: " . $e->getMessage());
                    $this->failCount++;
                    continue;
                }
            }

            // Secondary check: match by patient identity (norm + kodepoli) in BPJS date list
            $matchedBpjs = $this->findMatchingBpjsBooking([
                'tgl_registrasi' => $b['tanggalperiksa'],
                'no_rkm_medis'   => $b['no_rkm_medis'],
                'kd_poli_bpjs'   => $b['kodepoli'],
                'kd_dokter_bpjs' => $b['kodedokter'],
                'no_reg'         => $b['angkaantrean'],
                'no_ktp'         => $b['nik'],
                'no_peserta'     => $b['nomorkartu'],
            ], $b['nomorreferensi'] ?? '');
            if ($matchedBpjs && !empty($matchedBpjs['kodebooking'])) {
                try {
                    $this->db->markBookingAsSent($nb);
                    $this->log->info("[BLOCK 1] {$nb}: auto-synced statuskirim=Sudah (matched BPJS booking {$matchedBpjs['kodebooking']} for norm {$b['no_rkm_medis']})");
                    $this->successCount++;
                    continue;
                } catch (\PDOException $e) {
                    $this->log->error("[BLOCK 1] DB update failed for {$nb}: " . $e->getMessage());
                    $this->failCount++;
                    continue;
                }
            }

            // Fallback check: getListTask
            $listRes = $this->api->getListTask($nb);
            if ($listRes['success'] && !empty($listRes['data'])) {
                try {
                    $this->db->markBookingAsSent($nb);
                    $this->log->info("[BLOCK 1] {$nb}: auto-synced statuskirim=Sudah (found existing tasks on BPJS)");
                    $this->successCount++;
                    continue; // Skip /antrean/add since booking exists on BPJS
                } catch (\PDOException $e) {
                    $this->log->error("[BLOCK 1] DB update failed for {$nb}: " . $e->getMessage());
                    $this->failCount++;
                    continue;
                }
            }

            $payload = PayloadBuilder::jknBooking($b);

            $this->log->info("[BLOCK 1] {$nb}: SEND /antrean/add");
            $result = $this->api->addAntrean($payload);

            $code = $result['code'] ?? '';
            // 200=OK, 208=duplicate (already exists on BPJS) → accepted.
            // 201 is treated as a validation failure.
            if ($result['success'] || $code === '208') {
                try {
                    $this->db->markBookingAsSent($nb);
                    $this->log->info("[BLOCK 1] {$nb}: ✓ accepted (code={$code})");
                    $this->successCount++;
                } catch (\PDOException $e) {
                    $this->log->error("[BLOCK 1] DB update failed for {$nb}: " . $e->getMessage());
                    $this->failCount++;
                }
            } else {
                $this->log->warning("[BLOCK 1] {$nb}: ✗ {$code} — {$result['message']}");
                if (self::isThrottledAddError($result['message'] ?? '')) {
                    $this->failedAddThrottle[$b['no_rawat'] ?? $nb] = [
                        'time'   => time(),
                        'reason' => $result['message'] ?? 'Unknown error',
                    ];
                }
                $this->failCount++;
            }
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 2: Process cancellations
    // Java ANTROL-ROBOT.JAVA lines 149–225
    // ═══════════════════════════════════════════════════════════════════════

    private function processCancellations(string $dateFrom, string $dateTo): void
    {
        $this->log->info("──────────────────────────────────────────────────────────────");
        $this->log->info("[BLOCK 2] Processing cancellations...");

        try {
            $cancellations = $this->db->fetchPendingCancellations($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 2] DB query failed: " . $e->getMessage());
            $this->failCount++;
            return;
        }

        if (empty($cancellations)) {
            $this->log->debug("[BLOCK 2] No pending cancellations in reference tables.");
        } else {
            $this->log->info("[BLOCK 2] Found " . count($cancellations) . " cancellation(s) in reference tables.");

            foreach ($cancellations as $c) {
                $nb          = (string) $c['nobooking'];
                $noRawat     = (string) ($c['no_rawat_batal'] ?? '');
                $targetRawat = !empty($noRawat) ? $noRawat : $nb;
                $serviceDate = (string) ($c['tanggalperiksa'] ?? '');
                $waktuStr    = (string) ($c['tanggalbatal'] ?? date('Y-m-d H:i:s'));

                $this->dispatchCancellationWithTask99(
                    $nb,
                    $targetRawat,
                    (string) ($c['keterangan'] ?? 'Dibatalkan'),
                    (string) ($c['nomorreferensi'] ?? ''),
                    $serviceDate,
                    $waktuStr
                );
            }
        }

        // Step 3: Process unlinked cancelled patients from reg_periksa
        try {
            $unlinked = $this->db->fetchCancelledRegistrationsWithoutRef($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 2] DB query for unlinked cancellations failed: " . $e->getMessage());
            return;
        }

        foreach ($unlinked as $p) {
            $noRawat = $p['no_rawat'];
            if (isset($this->unregisteredCancelled[$noRawat])) {
                continue;
            }

            $matched = $this->findMatchingBpjsBooking($p, '', true, true);
            if (!$matched || empty($matched['kodebooking'])) {
                $this->unregisteredCancelled[$noRawat] = true;
                $this->log->debug("[BLOCK 2] {$noRawat}: cancelled in SIMRS but not found on BPJS (strict poli match) — clean skip (never /antrean/add)");
                continue;
            }

            $kb = (string) $matched['kodebooking'];
            if ($this->db->isBookingOwnedByActiveVisit($kb, $noRawat)) {
                $this->unregisteredCancelled[$noRawat] = true;
                $this->log->warning("[BLOCK 2] {$noRawat} ({$kb}): matched BPJS booking is owned by another active SIMRS visit — skipping cancellation to prevent cross-visit collision");
                continue;
            }

            $serviceDate = !empty($matched['tanggal']) ? (string) $matched['tanggal'] : (string) $p['tgl_registrasi'];
            $waktuStr = $serviceDate . ' ' . ($p['jam_reg'] ?? '12:00:00');

            if (($matched['status'] ?? '') === 'Batal') {
                $this->log->info("[BLOCK 2] {$noRawat} ({$kb}): already cancelled on BPJS — syncing local state");
                $this->db->saveToReferensiMobileJkn($p, $kb);
                $this->db->markCancellationAsSent('', $kb);
                $this->db->insertTaskId($noRawat, '99', $waktuStr);
                $this->successCount++;
                continue;
            }

            $this->log->info("[BLOCK 2] {$noRawat} ({$kb}): cancelled in SIMRS and active on BPJS — sending cancellation");
            $this->dispatchCancellationWithTask99(
                $kb,
                $noRawat,
                'Dibatalkan oleh admin',
                '',
                $serviceDate,
                $waktuStr,
                $p
            );
        }
    }

    /**
     * Dispatch /antrean/batal + Task 99 with safe monotonic timestamp fallback.
     * Ensures bookings cancelled after Task 4 transition to 'Batal' via Task 99
     * instead of failing with time_order or leaving BPJS stuck in 'Sedang dilayani'.
     */
    private function dispatchCancellationWithTask99(
        string $kodebooking,
        string $targetRawat,
        string $keterangan,
        string $nomorRef,
        string $serviceDate,
        string $candidateWaktu,
        ?array $patientForRefSave = null
    ): void {
        $result = $this->api->batalAntrean($kodebooking, $keterangan);
        $code   = (string) ($result['code'] ?? '');
        $msg    = (string) ($result['message'] ?? '');

        $isBatalSuccess = self::isCancellationResponse($code, $msg);
        $isPostTask4Blocked = ($code === '201' && str_contains(strtolower($msg), 'tidak dapat membatalkan'));

        // Proactively resolve a timestamp strictly > latest BPJS/local task when /antrean/batal is rejected
        $waktuStr = $candidateWaktu;
        if ($isPostTask4Blocked || !empty($serviceDate)) {
            $bpjsTasks = [];
            if ($isPostTask4Blocked) {
                $ltRes = $this->api->getListTask($kodebooking);
                if (!empty($ltRes['success']) && is_array($ltRes['data'])) {
                    foreach ($ltRes['data'] as $t) {
                        $tId = (string) ($t['taskid'] ?? '');
                        if ($tId !== '') {
                            $bpjsTasks[$tId] = $t;
                        }
                    }
                }
            }
            $localState = $this->db->loadTaskState($targetRawat);
            $effectiveDate = !empty($serviceDate) ? $serviceDate : date('Y-m-d', strtotime($candidateWaktu) ?: time());
            $waktuStr = self::resolveSafeCancelTimestamp($effectiveDate, $candidateWaktu, $bpjsTasks, $localState);
        }

        if ($isBatalSuccess) {
            if ($patientForRefSave !== null) {
                $this->db->saveToReferensiMobileJkn($patientForRefSave, $kodebooking);
            }
            $this->db->markCancellationAsSent($nomorRef, $kodebooking);
            if ($isPostTask4Blocked) {
                $this->log->info("[BLOCK 2] {$kodebooking}: /antrean/batal blocked post-service ({$code}) — escalating to safe-timestamp Task 99 ({$waktuStr})");
            } else {
                $this->log->info("[BLOCK 2] ✓ Cancelled booking {$kodebooking} on BPJS (code={$code})");
            }
            $this->successCount++;

            $r99 = $this->sendTaskId($kodebooking, $targetRawat, '99', $waktuStr, 'BLOCK 2');
            if (!$r99['ok'] && in_array($r99['reason'] ?? '', ['time_order', 'invalid_waktu'], true)) {
                $ltRes = $this->api->getListTask($kodebooking);
                $bpjsTasks = [];
                foreach (($ltRes['data'] ?? []) as $t) {
                    $tId = (string) ($t['taskid'] ?? '');
                    if ($tId !== '') {
                        $bpjsTasks[$tId] = $t;
                    }
                }
                $retryWaktu = self::resolveSafeCancelTimestamp(
                    !empty($serviceDate) ? $serviceDate : date('Y-m-d'),
                    $waktuStr,
                    $bpjsTasks,
                    $this->db->loadTaskState($targetRawat)
                );
                if ($retryWaktu !== $waktuStr) {
                    $this->log->info("[BLOCK 2] {$kodebooking}: retrying Task 99 with safe monotonic timestamp {$retryWaktu}");
                    $r99 = $this->sendTaskId($kodebooking, $targetRawat, '99', $retryWaktu, 'BLOCK 2');
                    $waktuStr = $retryWaktu;
                }
            }
            if (!$r99['ok'] && ($r99['reason'] ?? '') !== 'already_in_db') {
                $this->db->insertTaskId($targetRawat, '99', $waktuStr);
            }
            return;
        }

        // Fallback: /antrean/batal returned other error — try Task 99 with safe monotonic timestamp
        $this->log->warning("[BLOCK 2] /antrean/batal returned {$code} ({$msg}). Attempting fallback Task 99 ({$waktuStr})...");
        $r99 = $this->sendTaskId($kodebooking, $targetRawat, '99', $waktuStr, 'BLOCK 2');
        if (!$r99['ok'] && in_array($r99['reason'] ?? '', ['time_order', 'invalid_waktu'], true)) {
            $ltRes = $this->api->getListTask($kodebooking);
            $bpjsTasks = [];
            foreach (($ltRes['data'] ?? []) as $t) {
                $tId = (string) ($t['taskid'] ?? '');
                if ($tId !== '') {
                    $bpjsTasks[$tId] = $t;
                }
            }
            $retryWaktu = self::resolveSafeCancelTimestamp(
                !empty($serviceDate) ? $serviceDate : date('Y-m-d'),
                $waktuStr,
                $bpjsTasks,
                $this->db->loadTaskState($targetRawat)
            );
            if ($retryWaktu !== $waktuStr) {
                $r99 = $this->sendTaskId($kodebooking, $targetRawat, '99', $retryWaktu, 'BLOCK 2');
            }
        }
        if ($r99['ok'] || ($r99['reason'] ?? '') === 'already_in_db' || ($r99['reason'] ?? '') === 'cancelled_on_bpjs') {
            if ($patientForRefSave !== null) {
                $this->db->saveToReferensiMobileJkn($patientForRefSave, $kodebooking);
            }
            $this->db->markCancellationAsSent($nomorRef, $kodebooking);
            $this->log->info("[BLOCK 2] ✓ Fallback Task 99 accepted for booking {$kodebooking}. Cancellation finalized.");
            $this->successCount++;
        } else {
            $this->log->warning("[BLOCK 2] ✗ Cancel and Task 99 failed for {$kodebooking}: {$msg}");
            $this->failCount++;
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 3: JKN task chain processing
    // Java ANTROL-ROBOT.JAVA lines 227–692
    // ═══════════════════════════════════════════════════════════════════════

    private function processJknTasks(string $dateFrom, string $dateTo): void
    {
        $this->log->info("──────────────────────────────────────────────────────────────");
        $this->log->info("[BLOCK 3] Updating task IDs for JKN patients...");

        try {
            $patients = $this->db->fetchJknPatientsForTasks($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 3] DB query failed: " . $e->getMessage());
            $this->failCount++;
            return;
        }

        $total = count($patients);
        if ($total === 0) {
            $this->log->info("[BLOCK 3] No JKN patients with pending tasks.");
            return;
        }
        $this->log->info("[BLOCK 3] Processing {$total} JKN patient(s)...");

        // Eager Load Task States, Prescriptions, Racikan, SEP, Real SIMRS events, and Jadwal
        $noRawats              = array_column($patients, 'no_rawat');
        $batchContext          = $this->loadBatchClinicalContext($noRawats);
        $taskStates            = $batchContext['taskStates'];
        $noResepMap            = $batchContext['noResepMap'];
        $racikanSet            = $batchContext['racikanSet'];
        $jadwalDict            = $this->db->fetchAllJadwal();

        foreach ($patients as $idx => $p) {
            $noRawat     = $p['no_rawat'];
            $kodebooking = $p['nobooking'];
            $isJkn       = (($p['kd_pj'] ?? 'BPJ') === 'BPJ');
            $this->log->info("[BLOCK 3] ── Patient " . ($idx + 1) . "/{$total}: {$noRawat} ──");

            // Realign with BPJS date list if local nobooking is desynchronized or missing
            $existingBpjs = $this->findMatchingBpjsBooking($p, $p['nomorreferensi'] ?? '', false, true);
            if ($existingBpjs && !empty($existingBpjs['kodebooking'])) {
                $bpjsKb = (string) $existingBpjs['kodebooking'];
                if ($bpjsKb !== $kodebooking && !$this->db->isBookingOwnedByActiveVisit($bpjsKb, $noRawat)) {
                    $this->log->info("[BLOCK 3] {$noRawat}: realigned local booking code from '{$kodebooking}' to BPJS booking '{$bpjsKb}'");
                    $this->db->saveToReferensiMobileJkn($p, $bpjsKb, $p['nomorreferensi'] ?? '');
                    $kodebooking = $bpjsKb;
                }
            }

            // Load task state from pre-fetched dictionary
            $state = $taskStates[$noRawat] ?? ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];

            // Check for missing master data from LEFT JOIN (BUG-D: zero patient loss)
            if (empty($p['nm_dokter']) || empty($p['nm_poli'])) {
                $this->log->warning("[BLOCK 3] {$noRawat}: missing master data (nm_dokter='{$p['nm_dokter']}', nm_poli='{$p['nm_poli']}') — patient fetched but needs manual review");
            }

            // Resolve jadwal with dynamic fallback (never skip due to missing schedule)
            $hari   = $this->db->hariForDate($p['tgl_registrasi']);
            $jamReg = $p['jam_reg'] ?? '08:00:00';
            $jadwal = MobileJknDatabase::fetchJadwalWithFallback($jadwalDict, $hari, $p['kd_dokter'], $p['kd_poli'], $jamReg);

            // Load pre-fetched prescription number and racikan status (Fix #5)
            $noResep   = $noResepMap[$noRawat] ?? '';
            $isRacikan = isset($racikanSet[$noResep]);

            $realEvents = $this->buildRealEventsForPatient($noRawat, $batchContext);

            // Process task chain: 3 → 1 → 2 → 3 → 4 → 5 → [farmasi] → 6 → 7
            $this->processTaskChain($kodebooking, $noRawat, $p, $state, $jadwal, 'BLOCK 3', $isJkn, $noResep, $isRacikan, $realEvents, $existingBpjs['status'] ?? ($p['status'] ?? ''));
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 4: Missing on-site patients (ALL payer types)
    // Java ANTROL-ROBOT.JAVA lines 694–1770
    // Java does NOT filter by kd_pj in SQL — it checks per-patient in loop
    // ═══════════════════════════════════════════════════════════════════════

    private function processMissingOnsitePatients(string $dateFrom, string $dateTo): void
    {
        $this->log->info("──────────────────────────────────────────────────────────────");
        $this->log->info("[BLOCK 4] Processing missing on-site patients...");

        try {
            $patients = $this->db->fetchMissingOnsitePatients($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 4] DB query failed: " . $e->getMessage());
            $this->failCount++;
            return;
        }

        $total = count($patients);
        if ($total === 0) {
            $this->log->info("[BLOCK 4] No missing on-site patients found.");
            return;
        }
        $this->log->info("[BLOCK 4] Found {$total} missing on-site patient(s).");

        // Eager Load ALL dictionaries to prevent N+1 Queries (Fix #5, #7)
        $dokterDict  = $this->db->fetchAllDokterBpjsMappings();
        $poliDict    = $this->db->fetchAllPoliBpjsMappings();
        $jadwalDict  = $this->db->fetchAllJadwal();

        $noRawats     = array_column($patients, 'no_rawat');
        $batchContext = $this->loadBatchClinicalContext($noRawats);
        $taskStates   = $batchContext['taskStates'];
        $noResepMap   = $batchContext['noResepMap'];
        $racikanSet   = $batchContext['racikanSet'];

        foreach ($patients as $idx => $p) {
            $noRawat     = $p['no_rawat'];
            $kodebooking = $noRawat; // Java uses no_rawat as kodebooking for on-site
            $kdPj        = $p['kd_pj'] ?? '';
            $isJkn       = ($kdPj === 'BPJ');
            $this->log->info("[BLOCK 4] ── Patient " . ($idx + 1) . "/{$total}: {$noRawat} (kd_pj={$kdPj}) ──");

            // Check throttle for recurring HFIS / rujukan errors
            if (isset($this->failedAddThrottle[$noRawat])) {
                $throttled = $this->failedAddThrottle[$noRawat];
                if (time() - $throttled['time'] < 1800) {
                    $this->log->debug("[BLOCK 4] {$noRawat}: temporarily throttled (previously failed: {$throttled['reason']}) — skipping retry until throttle expires");
                    continue;
                }
            }

            // Check for missing master data from LEFT JOIN (BUG-D: zero patient loss)
            if (empty($p['nm_dokter']) || empty($p['nm_poli']) || empty($p['no_ktp']) || empty($p['no_peserta'])) {
                $this->log->warning("[BLOCK 4] {$noRawat}: missing master data (nm_dokter='{$p['nm_dokter']}', nm_poli='{$p['nm_poli']}', no_ktp='{$p['no_ktp']}', no_peserta='{$p['no_peserta']}') — patient fetched but needs manual review");
            }

            // Java: per-patient mapping lookup (lines 718–724)
            // Checked BEFORE lookupJadwal so clinics without BPJS mapping (e.g. U0021 Vaksin, IGDK)
            // or unmapped doctors are cleanly skipped at DEBUG level without false "no jadwal found" warnings.
            $dokterBpjs = $dokterDict[$p['kd_dokter']] ?? '';
            $poliBpjs   = $poliDict[$p['kd_poli']] ?? '';
            if (empty($dokterBpjs) || empty($poliBpjs)) {
                $this->log->debug("[BLOCK 4] {$noRawat}: unmapped polyclinic ({$p['kd_poli']}) or doctor ({$p['kd_dokter']}) in BPJS — skipping");
                continue;
            }

            // Resolve jadwal with dynamic fallback (never skip due to missing schedule)
            $hari   = $this->db->hariForDate($p['tgl_registrasi']);
            $jamReg = $p['jam_reg'] ?? '08:00:00';
            $jadwal = MobileJknDatabase::fetchJadwalWithFallback($jadwalDict, $hari, $p['kd_dokter'], $p['kd_poli'], $jamReg);

            $p['jam_mulai']      = $jadwal['jam_mulai'];
            $p['jam_selesai']    = $jadwal['jam_selesai'];
            $p['kuota']          = $jadwal['kuota'];
            $p['kd_dokter_bpjs'] = $dokterBpjs;
            $p['kd_poli_bpjs']   = $poliBpjs;

            // Clean up any stale records if no_rawat was recycled after previous patient cancellation/deletion
            if ($this->db->purgeStalePatientRecords($noRawat, $p['no_rkm_medis'] ?? '')) {
                $taskStates[$noRawat] = ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];
            }

            // Resolve kodebooking matching index.php (unified MAX+1 sequence when formatOnsiteKodebooking=true)
            $kodebooking = $this->db->fetchOrGenerateNobooking($p, $this->config->formatOnsiteKodebooking);

            // Load existing task state, prescription, racikan from pre-fetched dictionaries
            $state     = $taskStates[$noRawat] ?? ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];
            $noResep   = $noResepMap[$noRawat] ?? '';
            $isRacikan = isset($racikanSet[$noResep]);

            $nomorRef = $isJkn ? $this->db->fetchNomorReferensi($noRawat) : '';

            // ── Step 1: Pre-lookup in BPJS date list (Always check for ANY missing on-site patient) ──
            $existingBpjs = $this->findMatchingBpjsBooking($p, $nomorRef, false, true);
            if ($existingBpjs && !empty($existingBpjs['kodebooking']) && $this->db->isBookingOwnedByActiveVisit((string) $existingBpjs['kodebooking'], $noRawat)) {
                $this->log->debug("[BLOCK 4] {$noRawat}: matched BPJS booking {$existingBpjs['kodebooking']} belongs to another active visit — treating as new visit");
                $existingBpjs = null;
            }
            if ($existingBpjs && !empty($existingBpjs['kodebooking'])) {
                $bpjsKodebooking = (string) $existingBpjs['kodebooking'];
                $this->log->info("[BLOCK 4] {$noRawat}: recovered existing BPJS booking {$bpjsKodebooking} for norm {$p['no_rkm_medis']} (skipped /antrean/add)");
                $this->db->saveToReferensiMobileJkn($p, $bpjsKodebooking, $nomorRef);
                $kodebooking = $bpjsKodebooking;
                $this->successCount++;
            } else {
                // If not found in BPJS date list and Task 3 has not been sent locally, send /antrean/add
                if (($state['3'] ?? '') === '') {
                    // Check if JKN patient lacks referral/SEP number -> skip blind add
                    if (self::shouldSkipBlindJknAdd($p, $nomorRef)) {
                        $this->log->debug("[BLOCK 4] {$noRawat}: JKN patient without referral/SEP — waiting for SIMRS GUI / SEP before /antrean/add");
                        continue;
                    }

                    $payload  = PayloadBuilder::onsitePatient($p, $isJkn, $nomorRef, $kodebooking, $this->config->nomorantreanFormat);
                    $this->log->info("[BLOCK 4] {$noRawat} (kodebooking={$kodebooking}): SEND /antrean/add (jenispasien=" . ($isJkn ? 'JKN' : 'NON JKN') . ")");
                    $addResult = $this->api->addAntrean($payload);
                    $addCode   = $addResult['code'] ?? '';
                    if ($addResult['success'] || $addCode === '208') {
                        $this->db->saveToReferensiMobileJkn($p, $kodebooking, $nomorRef);
                        $this->log->info("[BLOCK 4] {$noRawat}: ✓ /antrean/add accepted (code={$addCode})");
                        $this->successCount++;
                    } else {
                        // Check if error is due to SEP already issued externally
                        if (self::isSepExternalError($addResult['message'] ?? '')) {
                            if ($this->recoverExternalSepBooking($p, $kodebooking, $nomorRef, 'BLOCK 4')) {
                                $this->successCount++;
                            } else {
                                $this->log->warning("[BLOCK 4] {$noRawat}: [SKIP-SEP-EXT] SEP External Exist ({$addCode}) — {$addResult['message']}");
                                $this->db->markBookingAsFailed($p, $kodebooking, $nomorRef);
                                $this->failCount++;
                                continue;
                            }
                        } else {
                            // Layer 2: Regex extraction from error message (e.g. "sudah digunakan pada kode booking X")
                            $recoveredKb = $this->extractKodebookingFromError($addResult['message'] ?? '');
                            if (!empty($recoveredKb)) {
                                $this->log->info("[BLOCK 4] {$noRawat}: recovered existing BPJS booking {$recoveredKb} from rejection message. Saving to DB.");
                                $this->db->saveToReferensiMobileJkn($p, $recoveredKb, $nomorRef);
                                $kodebooking = $recoveredKb;
                                $this->successCount++;
                            } else {
                                $errMsg = $addResult['message'] ?? 'Unknown error';
                                if (self::isThrottledAddError($errMsg)) {
                                    $this->failedAddThrottle[$noRawat] = [
                                        'time' => time(),
                                        'reason' => $errMsg
                                    ];
                                    $this->log->warning("[BLOCK 4] {$noRawat}: [THROTTLED-HFIS] {$errMsg} — throttling retries for 30 minutes");
                                }
                                $this->log->warning("[BLOCK 4] {$noRawat}: ✗ /antrean/add failed ({$addCode}) — {$errMsg}");
                                $this->db->deleteReferensiMobileJkn($noRawat, $kodebooking);
                                $this->failCount++;
                                continue; // Skip task chain because booking was not accepted on BPJS
                            }
                        }
                    }
                }
            }

            // Refresh validasi/status from DB when newly saved or recovered
            if (empty($p['validasi'])) {
                $savedRef = $this->db->fetchBookingByNoRawat($noRawat, $p['no_rkm_medis'] ?? '');
                if ($savedRef) {
                    $p['validasi'] = $savedRef['validasi'] ?? '';
                    $p['status']   = $savedRef['status'] ?? ($p['status'] ?? '');
                }
            }

            $realEvents = $this->buildRealEventsForPatient($noRawat, $batchContext);

            // Directly run the task chain
            $this->processTaskChain($kodebooking, $noRawat, $p, $state, $jadwal, 'BLOCK 4', $isJkn, $noResep, $isRacikan, $realEvents, $existingBpjs['status'] ?? '');
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Core: Per-patient task chain — exact Java robot logic
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Check if task chain processing should be deferred.
     * Booking creation (antrean/add) always runs immediately.
     * Task chain (updatewaktu) can be deferred until after polyclinic closes.
     */
    private function shouldDeferTaskChain(array $patient, string $hari, string $kdDokter, string $kdPoli): bool
    {
        if (!$this->config->deferTaskChain) return false;
        if ($patient['tgl_registrasi'] !== date('Y-m-d')) return false;

        $jadwalDict = $this->db->fetchAllJadwal();
        $jadwal = $this->db->lookupJadwal($jadwalDict, $hari, $kdDokter, $kdPoli);
        if (!$jadwal) return false;

        return date('H:i:s') < $jadwal['jam_selesai'];
    }

    /**
     * Check if a patient visit is past the pharmacy operational grace period (1 hour after clinic closes or past date).
     * Used by Smart Hybrid pharmacy to avoid leaving prescriptions dangling on BPJS.
     */
    public static function isPastGracePeriod(string $tglRegistrasi, string $jamSelesai, ?int $currentTime = null): bool
    {
        $now = $currentTime ?? time();
        $today = date('Y-m-d', $now);
        if ($tglRegistrasi < $today) {
            return true;
        }
        if ($tglRegistrasi > $today) {
            return false;
        }
        $closingTs = strtotime("{$tglRegistrasi} {$jamSelesai}");
        if ($closingTs === false) {
            return false;
        }
        return $now > ($closingTs + 3600);
    }

    /**
     * Check if BPJS /antrean/add error message indicates that SEP was already issued externally.
     */
    public static function isSepExternalError(string $message): bool
    {
        $msgLower = strtolower($message);
        return str_contains($msgLower, 'terbit sep') || str_contains($msgLower, 'sudah terbit sep');
    }

    /**
     * Check if a JKN patient should be skipped from blind /antrean/add when referral/SEP is missing.
     * Prevents rejecting with "data nomorreferensi belum sesuai" and burning sequence numbers.
     */
    public static function shouldSkipBlindJknAdd(array $patient, string $nomorRef): bool
    {
        $isJkn = (($patient['kd_pj'] ?? '') === 'BPJ');
        $cleanRef = trim($nomorRef);
        if ($isJkn && ($cleanRef === '' || $cleanRef === '-')) {
            return true;
        }
        return false;
    }

    /**
     * Check if BPJS cancellation response indicates that cancellation was accepted or already cancelled.
     */
    public static function isCancellationResponse(int|string $code, string $message): bool
    {
        $codeStr = (string) $code;
        $msgLower = strtolower($message);
        if ($codeStr === '200' || $codeStr === '208') {
            return true;
        }
        if ($codeStr === '201') {
            return str_contains($msgLower, 'tidak dapat membatalkan')
                || str_contains($msgLower, 'dibatalkan')
                || str_contains($msgLower, 'sudah batal')
                || str_contains($msgLower, 'terakhir 99');
        }
        return false;
    }

    /**
     * Check if BPJS error message indicates that Task 2 must be sent before advancing.
     */
    public static function isTask2DemandedError(string $message): bool
    {
        $msgLower = strtolower($message);
        return str_contains($msgLower, 'taskid=2 belum ada')
            || str_contains($msgLower, 'task id=2 belum ada')
            || (str_contains($msgLower, 'task=1 ada') && str_contains($msgLower, 'taskid=2 belum'));
    }

    /**
     * Check if BPJS /antrean/add error message indicates an HFIS master data mismatch or invalid referral that should be throttled.
     */
    public static function isThrottledAddError(string $message): bool
    {
        $msgLower = strtolower($message);
        return str_contains($msgLower, 'data dokter tidak ditemukan')
            || str_contains($msgLower, 'rujukan tidak valid')
            || str_contains($msgLower, 'limit hari tanggal pelayanan');
    }

    /**
     * Match SIMRS identity (NIK or BPJS card) against BPJS value that may be masked with asterisks (*).
     */
    public static function isMaskedIdentityMatch(string $simrsVal, string $bpjsVal): bool
    {
        $simrsClean = trim($simrsVal);
        $bpjsClean  = trim($bpjsVal);

        // Placeholder or empty values are ignored in matching
        if ($simrsClean === '' || $simrsClean === '-' || $bpjsClean === '' || $bpjsClean === '-') {
            return true;
        }

        // Handle masked values containing asterisks (e.g. "35************01" or "00*********84")
        if (str_contains($bpjsClean, '*')) {
            $prefix = rtrim(strstr($bpjsClean, '*', true) ?: '', '*');
            $suffix = ltrim(strrchr($bpjsClean, '*') ?: '', '*');
            if (strlen($simrsClean) !== strlen($bpjsClean)) {
                return false;
            }
            if ($prefix !== '' && !str_starts_with($simrsClean, $prefix)) {
                return false;
            }
            if ($suffix !== '' && !str_ends_with($simrsClean, $suffix)) {
                return false;
            }
            return true;
        }

        return $simrsClean === $bpjsClean;
    }

    /**
     * Resolve Task 3 anchor timestamp in hybrid mode.
     * - JKN (BPJ): requires printed SEP (hasSep=true) AND valid check-in timestamp (referensi_mobilejkn_bpjs.validasi).
     *   After grace period ($allowPastGraceFallback=true) with complete clinical evidence (SEP + pemeriksaan_ralan + stts=Sudah),
     *   falls back to pemeriksaan_ralan - 10 minutes on the service date.
     * - Non-JKN: uses reg_periksa tgl_registrasi + jam_reg.
     */
    public static function resolveHybridTask3Anchor(
        array  $patient,
        bool   $isJkn,
        bool   $hasSep,
        bool   $allowPastGraceFallback = false,
        string $earliestPemeriksaan = ''
    ): ?string {
        if ($isJkn) {
            if (!$hasSep) {
                return null;
            }
            $validasi = trim((string) ($patient['validasi'] ?? ''));
            if ($validasi !== '' && !str_starts_with($validasi, '0000')) {
                return substr($validasi, 0, 19);
            }
            if ($allowPastGraceFallback && $earliestPemeriksaan !== '' && !str_starts_with($earliestPemeriksaan, '0000')) {
                $tgl = trim((string) (!empty($patient['tanggalperiksa']) ? $patient['tanggalperiksa'] : ($patient['tgl_registrasi'] ?? '')));
                if ($tgl !== '' && !str_starts_with($tgl, '0000')) {
                    $pemTs = strtotime($earliestPemeriksaan);
                    if ($pemTs !== false) {
                        if (date('Y-m-d', $pemTs) !== $tgl) {
                            $pemTs = strtotime("{$tgl} " . date('H:i:s', $pemTs)) ?: $pemTs;
                        }
                        $dayStart = strtotime("{$tgl} 00:00:00") ?: $pemTs;
                        $t3Ts = max($dayStart + 180, $pemTs - 600);
                        if ($t3Ts >= $pemTs) {
                            $t3Ts = max($dayStart, $pemTs - 60);
                        }
                        return date('Y-m-d H:i:s', $t3Ts);
                    }
                }
            }
            return null;
        }

        $tgl = trim((string) (!empty($patient['tanggalperiksa']) ? $patient['tanggalperiksa'] : ($patient['tgl_registrasi'] ?? '')));
        if ($tgl === '' || str_starts_with($tgl, '0000')) {
            return null;
        }
        $jamReg = substr((string) ($patient['jam_reg'] ?? '08:00:00'), 0, 8);
        return "{$tgl} {$jamReg}";
    }

    /**
     * Check whether a visit has clinical/service evidence to justify end-of-day backfill after clinic closes.
     */
    public static function hasServiceEvidence(
        bool   $isJkn,
        bool   $hasSep,
        string $stts,
        bool   $hasPemeriksaan,
        bool   $hasResep
    ): bool {
        $clinicalDone = ($stts === 'Sudah') || $hasPemeriksaan || $hasResep;
        if ($isJkn) {
            return $hasSep && $clinicalDone;
        }
        return $clinicalDone;
    }

    /**
     * Load batch clinical/SEP/pharmacy context for a list of no_rawat (zero mutasi_berkas dependency).
     */
    private function loadBatchClinicalContext(array $noRawats): array
    {
        $noResepMap = $this->db->fetchBatchNoResep($noRawats);
        return [
            'taskStates'          => $this->db->fetchBatchTaskStates($noRawats),
            'noResepMap'          => $noResepMap,
            'racikanSet'          => $this->db->fetchBatchIsRacikan(array_filter(array_values($noResepMap))),
            'sepMap'              => $this->db->fetchBatchSep($noRawats),
            'pemeriksaanRangeMap' => $this->db->fetchBatchPemeriksaanRalanRange($noRawats),
            'resepRalanMap'       => $this->db->fetchBatchResepObatRalan($noRawats),
            'resepPenyerahanMap'  => $this->db->fetchBatchResepObatPenyerahan($noRawats),
        ];
    }

    /**
     * Build per-patient realEvents array from pre-loaded batch context.
     */
    private function buildRealEventsForPatient(string $noRawat, array $batchContext): array
    {
        $pemRange = $batchContext['pemeriksaanRangeMap'][$noRawat] ?? null;
        return [
            'has_sep' => isset($batchContext['sepMap'][$noRawat]),
            '4'       => $pemRange['first'] ?? '',
            '4_last'  => $pemRange['last'] ?? '',
            '6'       => $batchContext['resepRalanMap'][$noRawat] ?? '',
            '7'       => $batchContext['resepPenyerahanMap'][$noRawat] ?? '',
        ];
    }

    /**
     * When /antrean/add fails with external SEP error, re-verify BPJS to avoid falsely marking an active booking as 'Gagal'.
     */
    private function recoverExternalSepBooking(array $p, string &$kodebooking, string $nomorRef, string $label): bool
    {
        $noRawat = $p['no_rawat'] ?? '';
        // Invalidate per-cycle BPJS date cache so mid-cycle bookings from SIMRS GUI are immediately visible
        if (!empty($p['tanggalperiksa'])) {
            unset($this->bpjsDateCache[$p['tanggalperiksa']]);
        }
        if (!empty($p['tgl_registrasi'])) {
            unset($this->bpjsDateCache[$p['tgl_registrasi']]);
        }

        $existingBpjs = $this->findMatchingBpjsBooking($p, $nomorRef, false, true);
        if ($existingBpjs && !empty($existingBpjs['kodebooking']) && $this->db->isBookingOwnedByActiveVisit((string) $existingBpjs['kodebooking'], $noRawat)) {
            $this->log->debug("[{$label}] {$noRawat}: SEP recovery matched BPJS booking {$existingBpjs['kodebooking']} owned by another active visit — ignoring");
            $existingBpjs = null;
        }
        if ($existingBpjs && !empty($existingBpjs['kodebooking'])) {
            $bpjsKb = (string) $existingBpjs['kodebooking'];
            $origKb = $kodebooking;
            $this->log->info("[{$label}] {$noRawat}: SEP external error recovered — active BPJS booking {$bpjsKb} found in fresh date list");
            $this->db->saveToReferensiMobileJkn($p, $bpjsKb, $nomorRef);
            if ($origKb !== '' && $origKb !== $bpjsKb) {
                $this->db->reconcileFailedBooking($origKb, $bpjsKb, 'Checkin');
            } else {
                $this->db->recoverBookingStatus($bpjsKb, 'Checkin');
            }
            $kodebooking = $bpjsKb;
            return true;
        }

        // Secondary check: probe getListTask directly by candidate kodebooking / no_rawat
        foreach (array_unique(array_filter([$kodebooking, $noRawat])) as $candKb) {
            $listRes = $this->api->getListTask($candKb);
            if (!empty($listRes['success']) && !empty($listRes['data'])) {
                $origKb = $kodebooking;
                $this->log->info("[{$label}] {$noRawat}: SEP external error recovered — existing BPJS tasks found under {$candKb}");
                $this->db->saveToReferensiMobileJkn($p, $candKb, $nomorRef);
                if ($origKb !== '' && $origKb !== $candKb) {
                    $this->db->reconcileFailedBooking($origKb, $candKb, 'Checkin');
                } else {
                    $this->db->recoverBookingStatus($candKb, 'Checkin');
                }
                $kodebooking = $candKb;
                return true;
            }
        }

        return false;
    }

    /**
     * Reconcile active visits mistakenly marked status='Gagal' in referensi_mobilejkn_bpjs
     * when a matching active booking (e.g. slash-formatted kodebooking from SIMRS GUI) exists on BPJS.
     */
    private function reconcileFailedBookings(string $dateFrom, string $dateTo): void
    {
        try {
            $failedRows = $this->db->fetchFailedBookingsForReconcile($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->warning("[RECONCILE] DB query failed: " . $e->getMessage());
            return;
        }

        if (empty($failedRows)) {
            return;
        }

        $now = time();
        $refreshedDates = [];

        foreach ($failedRows as $f) {
            $oldKb   = (string) ($f['nobooking'] ?? '');
            $noRawat = (string) ($f['no_rawat'] ?? '');
            $tgl     = !empty($f['tanggalperiksa']) ? (string) $f['tanggalperiksa'] : (string) ($f['tgl_registrasi'] ?? '');
            if ($oldKb === '' || $tgl === '') {
                continue;
            }

            if (isset($this->failedReconcileThrottle[$oldKb]) && ($now - $this->failedReconcileThrottle[$oldKb]) < 600) {
                continue;
            }

            if (!isset($refreshedDates[$tgl])) {
                unset($this->bpjsDateCache[$tgl]);
                $refreshedDates[$tgl] = true;
            }

            $matched = $this->findMatchingBpjsBooking($f, (string) ($f['nomorreferensi'] ?? ''), false, true);
            $recoveredKb = (!empty($matched['kodebooking'])) ? (string) $matched['kodebooking'] : '';

            if ($recoveredKb === '') {
                foreach (array_unique(array_filter([$noRawat, $oldKb])) as $candKb) {
                    $listRes = $this->api->getListTask($candKb);
                    if (!empty($listRes['success']) && !empty($listRes['data'])) {
                        $recoveredKb = $candKb;
                        break;
                    }
                }
            }

            if ($recoveredKb !== '') {
                $this->db->reconcileFailedBooking($oldKb, $recoveredKb, 'Checkin');
                unset($this->failedReconcileThrottle[$oldKb]);
                $this->log->info("[RECONCILE] {$noRawat}: recovered failed booking '{$oldKb}' -> active BPJS booking '{$recoveredKb}' (Checkin)");
                $this->successCount++;
            } else {
                $this->failedReconcileThrottle[$oldKb] = $now;
            }
        }
    }

    /**
     * Process task chain 3→1→2→3→4→5→[farmasi]→6→7→[99] for a single patient.
     *
     * Modes:
     *  - hybrid (default): strict sequential real events during clinic hours; evidence-guarded backfill after grace period.
     *  - realtime: strict SIMRS events only (with grace-period fallback for pharmacy).
     *  - robot: legacy Gaussian inference.
     */
    private function processTaskChain(
        string $kodebooking,
        string $noRawat,
        array  $patient,
        array  $state,
        array  $jadwal,
        string $label,
        bool   $isJkn,
        string $noResep = '',
        bool   $isRacikan = false,
        array  $realEvents = [],
        string $bpjsStatus = ''
    ): void {
        $jamMulai    = $jadwal['jam_mulai'] ?? '08:00:00';
        $jamSelesai  = $jadwal['jam_selesai'] ?? '14:00:00';
        $bookingDate = !empty($patient['tanggalperiksa']) ? $patient['tanggalperiksa'] : $patient['tgl_registrasi'];
        $syncMode    = $this->config->syncMode;
        $isHybrid    = ($syncMode === 'hybrid');
        $isRealtime  = ($syncMode === 'realtime');
        $hasSep      = !empty($realEvents['has_sep']);
        $pastGrace   = self::isPastGracePeriod($bookingDate, $jamSelesai);
        $hasEvidence = self::hasServiceEvidence(
            $isJkn,
            $hasSep,
            (string) ($patient['stts'] ?? ''),
            !empty($realEvents['4']),
            !empty($noResep)
        );

        // Early abort if patient registration is marked as Batal
        if (($patient['stts'] ?? '') === 'Batal') {
            $this->log->debug("[{$label}] {$noRawat}: registration status is 'Batal' — skipping task chain");
            return;
        }

        // Preserve local Task 99 if BPJS already finalized this booking as Batal (avoid auto-sync/purge flip-flop)
        $hasLocal99 = ($state['99'] ?? '') !== '';
        $purgeCandidate99 = $hasLocal99 && ($patient['stts'] ?? '') !== 'Batal';
        if ($purgeCandidate99 && $bpjsStatus === 'Batal') {
            $this->log->debug("[{$label}] {$noRawat}: BPJS already finalized cancellation (Batal) — preserving local Task 99");
            return;
        }

        // Determine prescription info from pre-loaded data (Fix #5)
        $jenisresep = empty($noResep) ? 'Tidak ada' : ($isRacikan ? 'Racikan' : 'Non racikan');

        // Auto-clean: purge stale local Task 6/7 records if patient has no prescription (Fix: 6,148 TaskId=6 belum ada errors)
        if (empty($noResep) && $this->config->skipFarmasiNoResep) {
            if (($state['6'] ?? '') !== '' || ($state['7'] ?? '') !== '') {
                $this->db->deleteTaskId($noRawat, '6');
                $this->db->deleteTaskId($noRawat, '7');
                $state['6'] = '';
                $state['7'] = '';
                $state['waktu_6'] = '';
                $state['waktu_7'] = '';
                $this->log->info("[{$label}] {$noRawat}: purged stale local Task 6/7 records (no prescription, skipFarmasiNoResep=true)");
            }
        }

        // Smart-Bypass Caching: check if patient's active milestones are already fully completed locally
        $t2Done = ($state['2'] === 'Sudah' || $state['2'] === 'Bypass');
        $isCompleted = ($state['1'] === 'Sudah' && $t2Done && $state['3'] === 'Sudah' && $state['4'] === 'Sudah' && $state['5'] === 'Sudah');
        if ($isCompleted) {
            $hasPrescription = !empty($noResep);
            if ($hasPrescription || !$this->config->skipFarmasiNoResep) {
                $isCompleted = ($state['6'] === 'Sudah' && $state['7'] === 'Sudah');
            }
        }

        // If BPJS explicitly reported status is not 'Selesai dilayani' (e.g. 'Belum dilayani' or 'Sedang dilayani'), it cannot be completed on BPJS
        if (!empty($bpjsStatus) && $bpjsStatus !== 'Selesai dilayani' && $bpjsStatus !== 'Batal') {
            $isCompleted = false;
        }

        // Bidirectional auto-healing: only sync/double-check BPJS API if patient is NOT fully completed locally and not cancelled (or verifying local Task 99)
        $bpjsTasks = [];
        if ((!$isCompleted && !$hasLocal99) || $purgeCandidate99) {
            $bpjsTasks = $this->syncTaskStateFromBpjs($kodebooking, $noRawat, $state, $label, $bpjsStatus, $noResep);
        } else {
            $this->log->debug("[{$label}] {$noRawat}: patient is already completed locally or cancelled — skipping BPJS getlisttask verification");
        }

        if ($purgeCandidate99) {
            if (self::shouldPurgeLocalTask99((string) ($patient['stts'] ?? ''), $bpjsTasks, $bpjsStatus)) {
                $this->log->info("[{$label}] {$noRawat}: purging stale local Task 99 for active patient (stts='{$patient['stts']}', not cancelled on BPJS)");
                $this->db->deleteTaskId($noRawat, '99');
                $state['99'] = '';
            } else {
                $this->log->debug("[{$label}] {$noRawat}: BPJS confirmed Task 99 — skipping task chain without purging");
                return;
            }
        }

        // Terminal Guard: If patient is already completed (Task 7 completed or Task 5 completed without pharmacy) or cancelled, halt chain
        $isFinished = (($state['7'] ?? '') === 'Sudah')
            || (($state['5'] ?? '') === 'Sudah' && empty($noResep) && $this->config->skipFarmasiNoResep)
            || ($bpjsStatus === 'Selesai dilayani');
        if ($isFinished || ($state['99'] ?? '') !== '') {
            $this->log->debug("[{$label}] {$noRawat}: patient task chain is already completed/finalized — skipping further task chain processing");
            return;
        }

        // Defer task chain processing (but NOT booking creation)
        $hari = $this->db->hariForDate($patient['tgl_registrasi']);
        if ($this->shouldDeferTaskChain($patient, $hari, $patient['kd_dokter'], $patient['kd_poli'])) {
            $this->log->debug("[{$label}] {$noRawat}: deferring task chain until after polyclinic closes");
            return;
        }

        // ── Resolve Task 3 timestamp first as anchor for preceding tasks (Task 1 & 2) ──
        // Chain Rule: 3->1->2->3->4->5->(if prescription exists->6->7)
        $waktu3Str = $state['waktu_3'] ?? '';
        if (empty($waktu3Str)) {
            if ($isHybrid) {
                $allowFallback = $pastGrace && $hasSep && !empty($realEvents['4']) && (($patient['stts'] ?? '') === 'Sudah');
                $anchor3 = self::resolveHybridTask3Anchor($patient, $isJkn, $hasSep, $allowFallback, (string) ($realEvents['4'] ?? ''));
                if ($anchor3 === null) {
                    $this->log->debug("[{$label}] {$noRawat} TaskID 3: waiting for " . ($isJkn ? 'SEP + check-in validasi' : 'registration timestamp') . " — pausing task chain");
                    return;
                }
                if ($allowFallback && (empty($patient['validasi']) || str_starts_with((string) $patient['validasi'], '0000'))) {
                    $this->log->info("[{$label}] {$noRawat} TaskID 3: post-grace fallback without validasi (SEP + pemeriksaan + Sudah) -> {$anchor3}");
                }
                $waktu3Str = $anchor3;
            } elseif (!$isRealtime) {
                // Pure Robot Mode
                $waktu3Str = RobotInference::inferTask3($patient['tgl_registrasi'], $patient['jam_reg'] ?? '08:00:00', $jamMulai, $this->config->robotRanges);
            } else {
                $real3 = $realEvents['3'] ?? '';
                if (!empty($real3)) {
                    $waktu3Str = $real3;
                } else {
                    $this->log->debug("[{$label}] {$noRawat} TaskID 3: patient has not checked in — pausing task chain");
                    return;
                }
            }
        }

        if (strtotime($waktu3Str) > time()) {
            $this->log->debug("[{$label}] {$noRawat} TaskID 3: anchor {$waktu3Str} is in the future — pausing task chain");
            return;
        }

        $needResendTask3 = false;

        // ── Task 1: pendaftaran antrean ───────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['1'] === '') {
            $waktu1Str = RobotInference::inferPrecedingTask('1', $waktu3Str, $this->config->robotRanges);
            if (!empty($waktu1Str) && strtotime($waktu1Str) <= time()) {
                $r1 = $this->sendTaskId($kodebooking, $noRawat, '1', $waktu1Str, $label, $jenisresep);
                if ($r1['ok']) {
                    if (($r1['reason'] ?? '') === 'already_completed_on_bpjs') {
                        $state = $this->db->loadTaskState($noRawat);
                        $reached = (int) ($r1['last_taskid'] ?? 1);
                        for ($i = 1; $i <= $reached; $i++) {
                            $state[(string) $i] = 'Sudah';
                            $bpjsTasks[(string) $i] = true;
                        }
                    } else {
                        $state['1'] = 'Sudah';
                        $state['waktu_1'] = $waktu1Str;
                        $bpjsTasks['1'] = true;
                        if (($state['3'] ?? '') === 'Sudah') {
                            $needResendTask3 = true;
                        }
                    }
                } else {
                    $this->log->warning("[{$label}] {$noRawat} TaskID 1 failed ({$r1['reason']}) — halting task chain for this patient");
                    return;
                }
            }
        }

        // ── Task 2: pendaftaran dilayani ──────────────────────────────────
        if (($state['99'] ?? '') === '' && ($state['2'] ?? '') === '') {
            if ($state['1'] !== 'Sudah') {
                $this->log->debug("[{$label}] {$noRawat} TaskID 2: Task 1 is not completed — pausing task chain");
                return;
            }
            $waktu2Str = RobotInference::inferPrecedingTask('2', $waktu3Str, $this->config->robotRanges);
            // Monotonicity Gate: Ensure T1 < T2 < T3
            $t1Ts = strtotime($state['waktu_1'] ?? '');
            $t3TsAnchor = strtotime($waktu3Str);
            if ($t1Ts !== false && strtotime($waktu2Str) <= $t1Ts) {
                $waktu2Str = date('Y-m-d H:i:s', $t1Ts + 180);
            }
            if ($t3TsAnchor !== false && strtotime($waktu2Str) >= $t3TsAnchor && $t1Ts !== false) {
                $midTs = $t1Ts + (int) max(60, floor(($t3TsAnchor - $t1Ts) / 2));
                $waktu2Str = date('Y-m-d H:i:s', min($midTs, $t3TsAnchor - 60));
            }

            if (!empty($waktu2Str) && strtotime($waktu2Str) <= time()) {
                $r2 = $this->sendTaskId($kodebooking, $noRawat, '2', $waktu2Str, $label, $jenisresep);
                    if ($r2['ok']) {
                        if (($r2['reason'] ?? '') === 'already_completed_on_bpjs') {
                            $state = $this->db->loadTaskState($noRawat);
                            $reached = (int) ($r2['last_taskid'] ?? 2);
                            for ($i = 1; $i <= $reached; $i++) {
                                $state[(string) $i] = 'Sudah';
                                $bpjsTasks[(string) $i] = true;
                            }
                        } else {
                            $state['2'] = 'Sudah';
                            $state['waktu_2'] = $waktu2Str;
                            $bpjsTasks['2'] = true;
                            if (($state['3'] ?? '') === 'Sudah') {
                                $needResendTask3 = true;
                            }
                        }
                    } elseif (($r2['reason'] ?? '') === 'task2_not_valid') {
                    $this->log->info("[{$label}] {$noRawat} TaskID 2: not applicable for this booking (Mobile JKN direct check-in) — bypassing to Task 3");
                    $state['2'] = 'Bypass';
                } else {
                    $this->log->warning("[{$label}] {$noRawat} TaskID 2 failed ({$r2['reason']}) — halting task chain for this patient");
                    return;
                }
            }
        }

        // If Task 1 & 2 were backfilled after Task 3 was already sent, re-send Task 3 to keep BPJS state at 3 (3->1->2->3)
        if ($needResendTask3 && ($state['3'] ?? '') === 'Sudah' && !empty($waktu3Str) && strtotime($waktu3Str) <= time()) {
            $this->log->info("[{$label}] {$noRawat} TaskID 3: re-sending after Task 1/2 backfill to complete 3->1->2->3 sequence");
            $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep, true);
        }

        // ── Task 3: mulai tunggu poli ─────────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['3'] === '') {
            if ($state['2'] !== 'Sudah' && $state['2'] !== 'Bypass') {
                $this->log->debug("[{$label}] {$noRawat} TaskID 3: Task 2 is not completed — pausing task chain");
                return;
            }
            // Monotonicity Gate: Ensure T2 < T3 (or T1 < T3 if Task 2 is Bypassed)
            $prevTs = ($state['2'] === 'Bypass') ? strtotime($state['waktu_1'] ?? '') : strtotime($state['waktu_2'] ?? '');
            if ($prevTs !== false && strtotime($waktu3Str) <= $prevTs) {
                $waktu3Str = date('Y-m-d H:i:s', $prevTs + 180); // 3 minutes after preceding task
            }

            if (!empty($waktu3Str)) {
                $datajamTs = strtotime($waktu3Str);
                if ($datajamTs !== false && $datajamTs > time()) {
                    $this->log->debug("[{$label}] {$noRawat} TaskID 3: time {$waktu3Str} is in the future — wait");
                } else {
                    $r = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                    if ($r['ok']) {
                        $state['3'] = 'Sudah';
                        $state['waktu_3'] = $waktu3Str;
                        $bpjsTasks['3'] = true;

                        // ── Repeated Task 3 (1-2-3-3-4-5-6-7) ─────────────────────
                        if ($this->config->repeatTask3) {
                            $t3bTs = strtotime($waktu3Str) + 180; // 3 minutes after 1st Task 3
                            if ($t3bTs <= time()) {
                                $waktu3bStr = date('Y-m-d H:i:s', $t3bTs);
                                $r3b = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3bStr, $label, $jenisresep, true);
                                if ($r3b['ok']) {
                                    $state['waktu_3'] = $waktu3bStr;
                                }
                            }
                        }
                    } elseif (($r['reason'] ?? '') === 'preceding_tasks_missing') {
                        $missingId = $r['missing_taskid'] ?? null;
                        if ($this->healPrecedingTasks($kodebooking, $noRawat, $patient, $state, $jadwal, $label, $isJkn, '3', $jenisresep, $missingId, $noResep, $isRacikan)) {
                            if (($state['3'] ?? '') === 'Sudah') {
                                $bpjsTasks['3'] = true;
                            } else {
                                $retryR3 = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                                if ($retryR3['ok'] || ($retryR3['reason'] ?? '') === 'already_in_db') {
                                    $state['3'] = 'Sudah';
                                    $state['waktu_3'] = $waktu3Str;
                                    $bpjsTasks['3'] = true;
                                } else {
                                    $this->log->warning("[{$label}] {$noRawat} TaskID 3 retry failed — halting task chain");
                                    return;
                                }
                            }
                        } else {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 3 healing failed — halting task chain");
                            return;
                        }
                    } elseif (($r['reason'] ?? '') === 'booking_not_found') {
                        if ($patient['tgl_registrasi'] < date('Y-m-d')) {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 3 failed: booking_not_found, past date ({$patient['tgl_registrasi']}). Skipping — will retry next cycle.");
                            $state['3'] = 'Belum';
                            return;
                        } else {
                            $this->log->info("[{$label}] {$noRawat} TaskID 3 failed: booking_not_found. Triggering dynamic booking recovery...");

                            $nomorRef = $isJkn ? $this->db->fetchNomorReferensi($noRawat) : '';

                            // Pre-lookup in BPJS date list before sending /antrean/add
                            $existingBpjs = $this->findMatchingBpjsBooking($patient, $nomorRef, false, true);
                            if ($existingBpjs && !empty($existingBpjs['kodebooking']) && $this->db->isBookingOwnedByActiveVisit((string) $existingBpjs['kodebooking'], $noRawat)) {
                                $existingBpjs = null;
                            }
                            if ($existingBpjs && !empty($existingBpjs['kodebooking'])) {
                                $bpjsKb = (string) $existingBpjs['kodebooking'];
                                $this->log->info("[{$label}] {$noRawat}: recovered existing BPJS booking {$bpjsKb} for norm {$patient['no_rkm_medis']}");
                                $this->db->saveToReferensiMobileJkn($patient, $bpjsKb, $nomorRef);
                                $kodebooking = $bpjsKb;
                                $retryR = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                                if ($retryR['ok']) {
                                    $state['3'] = 'Sudah';
                                    $state['waktu_3'] = $waktu3Str;
                                    $bpjsTasks['3'] = true;
                                } else {
                                    $state['3'] = 'Belum';
                                    $this->log->warning("[{$label}] {$noRawat} TaskID 3 recovery retry failed — halting task chain");
                                    return;
                                }
                            } else {
                                // Dynamically resolve /antrean/add payload
                                $payload = null;
                                if ($isJkn) {
                                    $bookingData = $this->db->fetchBookingByNoRawat($noRawat, $patient['no_rkm_medis'] ?? '');
                                    if ($bookingData) {
                                        $payload = PayloadBuilder::jknBooking($bookingData);
                                    } else {
                                        $payload = PayloadBuilder::onsitePatient($patient, true, $nomorRef, '', $this->config->nomorantreanFormat);
                                    }
                                } else {
                                    $payload = PayloadBuilder::onsitePatient($patient, false, '', '', $this->config->nomorantreanFormat);
                                }

                                if ($payload) {
                                    $this->log->info("[{$label}] {$noRawat}: sending dynamic /antrean/add (jenispasien=" . ($isJkn ? 'JKN' : 'NON JKN') . ")");
                                    $addResult = $this->api->addAntrean($payload);
                                    $addCode   = $addResult['code'] ?? '';

                                    if ($addResult['success'] || $addCode === '208') {
                                        $this->log->info("[{$label}] {$noRawat}: dynamic /antrean/add recovery accepted (code={$addCode}). Retrying Task ID 3 immediately.");
                                        if ($isJkn && !empty($bookingData['nobooking'])) {
                                            $this->db->markBookingAsSent($bookingData['nobooking']);
                                        } else {
                                            $this->db->saveToReferensiMobileJkn($patient, $kodebooking, $nomorRef ?? '');
                                        }
                                        // Retry sending Task 3
                                        $retryR = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                                        if ($retryR['ok']) {
                                            $state['3'] = 'Sudah';
                                            $state['waktu_3'] = $waktu3Str;
                                            $bpjsTasks['3'] = true;
                                        } else {
                                            $state['3'] = 'Belum';
                                            $this->log->warning("[{$label}] {$noRawat} TaskID 3 recovery retry failed — halting task chain");
                                            return;
                                        }
                                    } else {
                                        // Regex error recovery
                                        $recoveredKb = $this->extractKodebookingFromError($addResult['message'] ?? '');
                                        if (!empty($recoveredKb)) {
                                            $this->log->info("[{$label}] {$noRawat}: recovered existing BPJS booking {$recoveredKb} from error message.");
                                            $this->db->saveToReferensiMobileJkn($patient, $recoveredKb, $nomorRef);
                                            $kodebooking = $recoveredKb;
                                            $retryR = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                                            if ($retryR['ok']) {
                                                $state['3'] = 'Sudah';
                                                $state['waktu_3'] = $waktu3Str;
                                                $bpjsTasks['3'] = true;
                                            } else {
                                                $state['3'] = 'Belum';
                                                $this->log->warning("[{$label}] {$noRawat} TaskID 3 recovery retry failed — halting task chain");
                                                return;
                                            }
                                        } else {
                                            $this->log->warning("[{$label}] {$noRawat}: dynamic /antrean/add recovery failed ({$addCode}): {$addResult['message']}");
                                            $this->db->deleteReferensiMobileJkn($noRawat, $kodebooking);
                                            $state['3'] = 'Belum';
                                            return;
                                        }
                                    }
                                } else {
                                    $this->log->error("[{$label}] {$noRawat}: failed to resolve booking payload for dynamic recovery");
                                    $state['3'] = 'Belum';
                                    return;
                                }
                            }
                        }
                    } else {
                        $state['3'] = 'Belum';
                        $this->log->warning("[{$label}] {$noRawat} TaskID 3 failed ({$r['reason']}) — halting task chain");
                        return;
                    }
                }
            } else {
                $this->log->debug("[{$label}] {$noRawat} TaskID 3: patient has not checked in (waiting for digital/physical check-in or SEP) — pausing task chain");
                return;
            }
        }

        // ── Task 4: mulai pelayanan poli ──────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['4'] === '') {
            // Strict Sequential Prerequisite Gating: Tasks 1, 2, and 3 MUST all be completed (Task 2 may be Bypassed for Mobile JKN)
            $t2Valid = ($state['2'] === 'Sudah' || $state['2'] === 'Bypass');
            if ($state['1'] !== 'Sudah' || !$t2Valid || $state['3'] !== 'Sudah') {
                $this->log->warning("[{$label}] {$noRawat} TaskID 4: preceding tasks not complete (T1={$state['1']}, T2={$state['2']}, T3={$state['3']}) — halting task chain");
                return;
            }

            $prevWaktu = $state['waktu_3'] ?? '';
            if ($isHybrid) {
                $waktu4Str = $realEvents['4'] ?? '';
                if (empty($waktu4Str)) {
                    if ($pastGrace && $hasEvidence) {
                        $waktu4Str = RobotInference::infer('4', $prevWaktu, false, $this->config->robotRanges);
                        if (!empty($waktu4Str)) {
                            $this->log->info("[{$label}] {$noRawat} TaskID 4: past grace period with evidence — auto-inferred ({$waktu4Str})");
                        }
                    } else {
                        $this->log->debug("[{$label}] {$noRawat} TaskID 4: waiting for pemeriksaan_ralan" . ($pastGrace ? ' (no service evidence)' : ''));
                        return;
                    }
                }
            } elseif (!$isRealtime) {
                $openTime = $patient['tgl_registrasi'] . ' ' . $jamMulai;
                $inferBase = (strtotime($prevWaktu) < strtotime($openTime)) ? $openTime : $prevWaktu;
                $waktu4Str = RobotInference::infer('4', $inferBase, false, $this->config->robotRanges);
            } else {
                // Realtime Mode: strictly from real SIMRS tables
                $waktu4Str = $realEvents['4'] ?? '';
            }

            if (!empty($waktu4Str)) {
                $targetDate = $bookingDate;
                if (date('Y-m-d', strtotime($waktu4Str)) !== $targetDate) {
                    $timePart  = date('H:i:s', strtotime($waktu4Str));
                    $waktu4Str = "{$targetDate} {$timePart}";
                }
                $t3Ts = strtotime($prevWaktu);
                if ($t3Ts !== false && strtotime($waktu4Str) <= $t3Ts) {
                    $waktu4Str = date('Y-m-d H:i:s', $t3Ts + 180);
                }
                if (strtotime($waktu4Str) <= time()) {
                    $r4 = $this->sendTaskId($kodebooking, $noRawat, '4', $waktu4Str, $label, $jenisresep);
                    if ($r4['ok']) {
                        $state['4'] = 'Sudah';
                        $state['waktu_4'] = $waktu4Str;
                        $bpjsTasks['4'] = true;
                    } elseif (($r4['reason'] ?? '') === 'preceding_tasks_missing') {
                        $missingId = $r4['missing_taskid'] ?? null;
                        if ($this->healPrecedingTasks($kodebooking, $noRawat, $patient, $state, $jadwal, $label, $isJkn, '4', $jenisresep, $missingId, $noResep, $isRacikan)) {
                            $retryR4 = $this->sendTaskId($kodebooking, $noRawat, '4', $waktu4Str, $label, $jenisresep);
                            if ($retryR4['ok'] || ($retryR4['reason'] ?? '') === 'already_in_db') {
                                $state['4'] = 'Sudah';
                                $state['waktu_4'] = $waktu4Str;
                                $bpjsTasks['4'] = true;
                            } else {
                                $this->log->warning("[{$label}] {$noRawat} TaskID 4 retry failed — halting task chain");
                                return;
                            }
                        } else {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 4 healing failed — halting task chain");
                            return;
                        }
                    } else {
                        $this->log->warning("[{$label}] {$noRawat} TaskID 4 failed ({$r4['reason']}) — halting task chain");
                        return;
                    }
                }
            } else {
                $this->log->debug("[{$label}] {$noRawat} TaskID 4: real SIMRS event missing — waiting for examination entry in pemeriksaan_ralan / mutasi_berkas");
                return;
            }
        }

        // ── Task 5: selesai pelayanan poli ────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['5'] === '') {
            if ($state['4'] !== 'Sudah') {
                $this->log->debug("[{$label}] {$noRawat} TaskID 5: Task 4 is not completed — pausing task chain");
                return;
            }

            $prevWaktu = $state['waktu_4'] ?? '';

            if ($isHybrid) {
                $sttsSudah = (($patient['stts'] ?? '') === 'Sudah');
                if ($sttsSudah) {
                    $resepTs = !empty($realEvents['6']) ? strtotime($realEvents['6']) : false;
                    $t4Ts    = strtotime($prevWaktu);
                    if ($bookingDate === date('Y-m-d') && ($resepTs === false || time() < $resepTs)) {
                        $waktu5Str = date('Y-m-d H:i:s');
                    } else {
                        $lastPem = $realEvents['4_last'] ?? '';
                        if (!empty($lastPem) && $t4Ts !== false && strtotime($lastPem) > $t4Ts) {
                            $waktu5Str = $lastPem;
                        } else {
                            $waktu5Str = RobotInference::infer('5', $prevWaktu, false, $this->config->robotRanges);
                        }
                        if ($resepTs !== false && !empty($waktu5Str) && strtotime($waktu5Str) >= $resepTs && $t4Ts !== false) {
                            $mid = $t4Ts + (int) max(60, floor(($resepTs - $t4Ts) / 2));
                            $waktu5Str = date('Y-m-d H:i:s', min($mid, $resepTs - 60));
                        }
                    }
                } elseif ($pastGrace && $hasEvidence) {
                    $waktu5Str = RobotInference::infer('5', $prevWaktu, false, $this->config->robotRanges);
                    if (!empty($waktu5Str)) {
                        $this->log->info("[{$label}] {$noRawat} TaskID 5: past grace period with evidence — auto-inferred ({$waktu5Str})");
                    }
                } else {
                    $this->log->debug("[{$label}] {$noRawat} TaskID 5: waiting for reg_periksa.stts='Sudah'");
                    return;
                }
            } elseif (!$isRealtime) {
                // Pure Robot Mode
                $waktu5Str = RobotInference::infer('5', $prevWaktu, false, $this->config->robotRanges);
            } else {
                // Realtime Mode: strictly from real SIMRS tables
                $waktu5Str = $realEvents['5'] ?? '';
                if (empty($waktu5Str) && ($patient['stts'] ?? '') === 'Sudah' && $patient['tgl_registrasi'] === date('Y-m-d')) {
                    $waktu5Str = date('Y-m-d H:i:s');
                }
            }

            if (!empty($waktu5Str)) {
                $targetDate = $bookingDate;
                if (date('Y-m-d', strtotime($waktu5Str)) !== $targetDate) {
                    $timePart  = date('H:i:s', strtotime($waktu5Str));
                    $waktu5Str = "{$targetDate} {$timePart}";
                }
                $t4Ts = strtotime($prevWaktu);
                if ($t4Ts !== false && strtotime($waktu5Str) <= $t4Ts) {
                    $waktu5Str = date('Y-m-d H:i:s', $t4Ts + 180);
                }
                if (strtotime($waktu5Str) <= time()) {
                    $r5 = $this->sendTaskId($kodebooking, $noRawat, '5', $waktu5Str, $label, $jenisresep);
                    if ($r5['ok']) {
                        $state['5'] = 'Sudah';
                        $state['waktu_5'] = $waktu5Str;
                        $bpjsTasks['5'] = true;
                    } elseif (($r5['reason'] ?? '') === 'preceding_tasks_missing') {
                        $missingId = $r5['missing_taskid'] ?? null;
                        if ($this->healPrecedingTasks($kodebooking, $noRawat, $patient, $state, $jadwal, $label, $isJkn, '5', $jenisresep, $missingId, $noResep, $isRacikan)) {
                            $retryR5 = $this->sendTaskId($kodebooking, $noRawat, '5', $waktu5Str, $label, $jenisresep);
                            if ($retryR5['ok'] || ($retryR5['reason'] ?? '') === 'already_in_db') {
                                $state['5'] = 'Sudah';
                                $state['waktu_5'] = $waktu5Str;
                                $bpjsTasks['5'] = true;
                            } else {
                                $this->log->warning("[{$label}] {$noRawat} TaskID 5 retry failed — halting task chain");
                                return;
                            }
                        } else {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 5 healing failed — halting task chain");
                            return;
                        }
                    } else {
                        $this->log->warning("[{$label}] {$noRawat} TaskID 5 failed ({$r5['reason']}) — halting task chain");
                        return;
                    }
                }
            } else {
                $this->log->debug("[{$label}] {$noRawat} TaskID 5: real SIMRS event missing — waiting for polyclinic completion in mutasi_berkas / reg_periksa.stts='Sudah'");
                return;
            }
        }

        // Terminal Check after Task 5: If no prescription and skipFarmasiNoResep=true, finalize visit now
        if (($state['5'] ?? '') === 'Sudah' && empty($noResep) && $this->config->skipFarmasiNoResep) {
            $this->log->info("[{$label}] {$noRawat}: visit completed at TaskID 5 (no prescription, skipFarmasiNoResep=true) — finalizing chain");
            return;
        }

        // ── Farmasi + Task 6 ──────────────────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['6'] === '') {
            if ($state['5'] !== 'Sudah') {
                $this->log->debug("[{$label}] {$noRawat} TaskID 6: Task 5 is not completed — pausing task chain");
                return;
            }

            if (empty($noResep) && $this->config->skipFarmasiNoResep) {
                $this->log->info("[{$label}] {$noRawat} TaskID 6,7: skip — no resep (MOBILEJKN_SKIP_FARMASI_NO_RESEP=true)");
                return;
            } else {
                $prevWaktu = $state['waktu_5'] ?? '';

                if (!$isHybrid && !$isRealtime) {
                    // Pure Robot Mode
                    $waktu6Str = RobotInference::infer('6', $prevWaktu, $isRacikan, $this->config->robotRanges);
                } else {
                    // Hybrid / Realtime Mode: strictly from real SIMRS tables first, fallback to inference if past grace period
                    $waktu6Str = $realEvents['6'] ?? '';
                    if (empty($waktu6Str) && $pastGrace) {
                        $waktu6Str = RobotInference::infer('6', $prevWaktu, $isRacikan, $this->config->robotRanges);
                        $this->log->info("[{$label}] {$noRawat} TaskID 6: clinic closed > 1h / past date — auto-inferred Task 6 ({$waktu6Str})");
                    }
                }

                if (!empty($waktu6Str)) {
                    $targetDate = $bookingDate;
                    if (date('Y-m-d', strtotime($waktu6Str)) !== $targetDate) {
                        $timePart  = date('H:i:s', strtotime($waktu6Str));
                        $waktu6Str = "{$targetDate} {$timePart}";
                    }
                    $this->sendFarmasi($kodebooking, $noRawat, $noResep);
                    $t5Ts = strtotime($prevWaktu);
                    if ($t5Ts !== false && strtotime($waktu6Str) <= $t5Ts) {
                        $waktu6Str = date('Y-m-d H:i:s', $t5Ts + 180);
                    }
                    if (strtotime($waktu6Str) <= time()) {
                        $r6 = $this->sendTaskId($kodebooking, $noRawat, '6', $waktu6Str, $label, $jenisresep);
                        if ($r6['ok']) {
                            $state['6'] = 'Sudah';
                            $state['waktu_6'] = $waktu6Str;
                            $bpjsTasks['6'] = true;
                        } elseif (($r6['reason'] ?? '') === 'preceding_tasks_missing') {
                            $missingId = $r6['missing_taskid'] ?? null;
                            if ($this->healPrecedingTasks($kodebooking, $noRawat, $patient, $state, $jadwal, $label, $isJkn, '6', $jenisresep, $missingId, $noResep, $isRacikan)) {
                                $retryR6 = $this->sendTaskId($kodebooking, $noRawat, '6', $waktu6Str, $label, $jenisresep);
                                if ($retryR6['ok'] || ($retryR6['reason'] ?? '') === 'already_in_db') {
                                    $state['6'] = 'Sudah';
                                    $state['waktu_6'] = $waktu6Str;
                                    $bpjsTasks['6'] = true;
                                } else {
                                    $this->log->warning("[{$label}] {$noRawat} TaskID 6 retry failed — halting task chain");
                                    return;
                                }
                            } else {
                                $this->log->warning("[{$label}] {$noRawat} TaskID 6 healing failed — halting task chain");
                                return;
                            }
                        } else {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 6 failed ({$r6['reason']}) — halting task chain");
                            return;
                        }
                    }
                } else {
                    $this->log->debug("[{$label}] {$noRawat} TaskID 6: real SIMRS event missing — waiting for prescription in resep_obat");
                    return;
                }
            }
        }

        // ── Task 7: selesai farmasi ───────────────────────────────────────
        if (($state['99'] ?? '') === '' && $state['7'] === '') {
            if (empty($noResep) && $this->config->skipFarmasiNoResep) {
                return;
            }
            if ($state['6'] !== 'Sudah') {
                $this->log->debug("[{$label}] {$noRawat} TaskID 7: Task 6 is not completed — pausing task chain");
                return;
            }

            $prevWaktu = $state['waktu_6'] ?? '';

            if (!$isHybrid && !$isRealtime) {
                // Pure Robot Mode
                $waktu7Str = RobotInference::infer('7', $prevWaktu, $isRacikan, $this->config->robotRanges);
            } else {
                // Hybrid / Realtime Mode: strictly from real SIMRS tables first, fallback to inference if past grace period
                $waktu7Str = $realEvents['7'] ?? '';
                if (empty($waktu7Str) && $pastGrace) {
                    $waktu7Str = RobotInference::infer('7', $prevWaktu, $isRacikan, $this->config->robotRanges);
                    $this->log->info("[{$label}] {$noRawat} TaskID 7: clinic closed > 1h / past date — auto-inferred Task 7 ({$waktu7Str})");
                }
            }

            if (!empty($waktu7Str)) {
                $targetDate = $bookingDate;
                if (date('Y-m-d', strtotime($waktu7Str)) !== $targetDate) {
                    $timePart  = date('H:i:s', strtotime($waktu7Str));
                    $waktu7Str = "{$targetDate} {$timePart}";
                }
                $t6Ts = strtotime($prevWaktu);
                if ($t6Ts !== false && strtotime($waktu7Str) <= $t6Ts) {
                    $waktu7Str = date('Y-m-d H:i:s', $t6Ts + 180);
                }
                if (strtotime($waktu7Str) <= time()) {
                    $r7 = $this->sendTaskId($kodebooking, $noRawat, '7', $waktu7Str, $label, $jenisresep);
                    if ($r7['ok']) {
                        $state['7'] = 'Sudah';
                        $state['waktu_7'] = $waktu7Str;
                        $bpjsTasks['7'] = true;
                    } elseif (($r7['reason'] ?? '') === 'preceding_tasks_missing') {
                        $missingId = $r7['missing_taskid'] ?? null;
                        if ($this->healPrecedingTasks($kodebooking, $noRawat, $patient, $state, $jadwal, $label, $isJkn, '7', $jenisresep, $missingId, $noResep, $isRacikan)) {
                            $retryR7 = $this->sendTaskId($kodebooking, $noRawat, '7', $waktu7Str, $label, $jenisresep);
                            if ($retryR7['ok'] || ($retryR7['reason'] ?? '') === 'already_in_db') {
                                $state['7'] = 'Sudah';
                                $state['waktu_7'] = $waktu7Str;
                                $bpjsTasks['7'] = true;
                            } else {
                                $this->log->warning("[{$label}] {$noRawat} TaskID 7 retry failed — halting task chain");
                                return;
                            }
                        } else {
                            $this->log->warning("[{$label}] {$noRawat} TaskID 7 healing failed — halting task chain");
                            return;
                        }
                    } else {
                        $this->log->warning("[{$label}] {$noRawat} TaskID 7 failed ({$r7['reason']}) — halting task chain");
                        return;
                    }
                }
            } else {
                $this->log->debug("[{$label}] {$noRawat} TaskID 7: real SIMRS event missing — waiting for drug dispensing in resep_obat (tgl_penyerahan + jam_penyerahan)");
                return;
            }
        }

        // ── Task 99: cancellation ─────────────────────────────────────────
        // Fix #6: Use 'stts' column from the query result instead of per-patient DB call
        if (($state['99'] ?? '') === '') {
            if (($patient['stts'] ?? '') === 'Batal') {
                $targetDate = $patient['tgl_registrasi'];
                $jamReg = substr($patient['jam_reg'] ?? '12:00:00', 0, 8);
                $cancelStr = "{$targetDate} {$jamReg}";
                $this->sendTaskId($kodebooking, $noRawat, '99', $cancelStr, $label, $jenisresep);
            }
        }
    }

    /**
     * Auto-heal missing preceding tasks (Task 1, 2, 3) when BPJS rejects Task N
     * with "TaskId=X belum ada" or "preceding_tasks_missing".
     */
    private function healPrecedingTasks(
        string $kodebooking,
        string $noRawat,
        array  $patient,
        array  &$state,
        array  $jadwal,
        string $label,
        bool   $isJkn,
        string $targetTaskId,
        string $jenisresep,
        ?string $missingTaskId = null,
        string $noResep = '',
        bool   $isRacikan = false
    ): bool {
        $missingId = $missingTaskId ?? (string)((int)$targetTaskId - 1);
        $this->log->warning("[HEAL] {$noRawat}: BPJS rejected TaskID {$targetTaskId} because preceding TaskID {$missingId} is missing. Initiating auto-healing...");

        // If target or missing task is pharmacy related but patient has no prescription:
        if (($missingId === '6' || $missingId === '7' || $targetTaskId === '6' || $targetTaskId === '7') && empty($noResep) && $this->config->skipFarmasiNoResep) {
            $this->log->info("[HEAL] {$noRawat}: TaskID {$missingId} requested but patient has no prescription — purging local Task 6/7 and finalizing at TaskID 5");
            $this->db->deleteTaskId($noRawat, '6');
            $this->db->deleteTaskId($noRawat, '7');
            $state['6'] = '';
            $state['7'] = '';
            $state['waktu_6'] = '';
            $state['waktu_7'] = '';
            return false;
        }

        $jamMulai  = $jadwal['jam_mulai'] ?? '08:00:00';
        $waktu3Str = $state['waktu_3'] ?? '';
        if (empty($waktu3Str)) {
            if ($this->config->syncMode === 'hybrid') {
                $hasSep = !empty($this->db->fetchBatchSep([$noRawat])[$noRawat]);
                $pemRow = $this->db->fetchBatchPemeriksaanRalanRange([$noRawat])[$noRawat] ?? null;
                $earliestPem = (string) ($pemRow['first'] ?? '');
                $bookingDate = !empty($patient['tanggalperiksa']) ? (string) $patient['tanggalperiksa'] : (string) ($patient['tgl_registrasi'] ?? '');
                $pastGrace = self::isPastGracePeriod($bookingDate, $jadwal['jam_selesai'] ?? '14:00:00');
                $allowFallback = $pastGrace && $hasSep && $earliestPem !== '' && (($patient['stts'] ?? '') === 'Sudah');
                $waktu3Str = self::resolveHybridTask3Anchor($patient, $isJkn, $hasSep, $allowFallback, $earliestPem) ?? '';
            } else {
                $waktu3Str = RobotInference::inferTask3($patient['tgl_registrasi'], $patient['jam_reg'] ?? '08:00:00', $jamMulai, $this->config->robotRanges);
            }
        }
        if (empty($waktu3Str) || strtotime($waktu3Str) > time()) {
            return false;
        }

        // 1. Heal Task 1 if needed
        if ($missingId === '1' || ($state['1'] ?? '') !== 'Sudah') {
            $this->db->deleteTaskId($noRawat, '1');
            $waktu1Str = RobotInference::inferPrecedingTask('1', $waktu3Str, $this->config->robotRanges);
            if (!empty($waktu1Str)) {
                $r1 = $this->sendTaskId($kodebooking, $noRawat, '1', $waktu1Str, $label, $jenisresep);
                if ($r1['ok']) {
                    $state['1'] = 'Sudah';
                    $state['waktu_1'] = $waktu1Str;
                    $this->log->info("[HEAL] {$noRawat}: ✓ TaskID 1 auto-healed on BPJS.");
                }
            }
        }

        // 2. Heal Task 2 if needed (BPJS Rule: If Task 1 exists on BPJS, Task 2 is MANDATORY before Task 3/4 can be accepted!)
        $isT2Demanded = ($missingId === '2') || (($state['1'] ?? '') === 'Sudah' && ($state['2'] ?? '') !== 'Sudah');
        if ($isT2Demanded) {
            $this->db->deleteTaskId($noRawat, '2');
            $waktu2Str = RobotInference::inferPrecedingTask('2', $waktu3Str, $this->config->robotRanges);
            $t1Ts = strtotime($state['waktu_1'] ?? '');
            $t3TsAnchor = strtotime($waktu3Str);
            if ($t1Ts !== false && strtotime($waktu2Str) <= $t1Ts) {
                $waktu2Str = date('Y-m-d H:i:s', $t1Ts + 180);
            }
            if ($t3TsAnchor !== false && strtotime($waktu2Str) >= $t3TsAnchor && $t1Ts !== false) {
                $midTs = $t1Ts + (int) max(60, floor(($t3TsAnchor - $t1Ts) / 2));
                $waktu2Str = date('Y-m-d H:i:s', min($midTs, $t3TsAnchor - 60));
            }
            if (!empty($waktu2Str)) {
                $r2 = $this->sendTaskId($kodebooking, $noRawat, '2', $waktu2Str, $label, $jenisresep);
                if ($r2['ok'] || ($r2['reason'] ?? '') === 'already_in_db') {
                    $state['2'] = 'Sudah';
                    $state['waktu_2'] = $waktu2Str;
                    $this->log->info("[HEAL] {$noRawat}: ✓ TaskID 2 auto-healed on BPJS.");
                }
            }
        }

        // 3. Heal Task 3 if needed
        if ($missingId === '3' || ($targetTaskId >= 4 && ($state['3'] ?? '') !== 'Sudah')) {
            $this->db->deleteTaskId($noRawat, '3');
            $t2Ts = strtotime($state['waktu_2'] ?? '');
            if ($t2Ts !== false && strtotime($waktu3Str) <= $t2Ts) {
                $waktu3Str = date('Y-m-d H:i:s', $t2Ts + 180);
            }
            if (!empty($waktu3Str)) {
                $r3 = $this->sendTaskId($kodebooking, $noRawat, '3', $waktu3Str, $label, $jenisresep);
                if ($r3['ok'] || ($r3['reason'] ?? '') === 'already_in_db') {
                    $state['3'] = 'Sudah';
                    $state['waktu_3'] = $waktu3Str;
                    $this->log->info("[HEAL] {$noRawat}: ✓ TaskID 3 auto-healed on BPJS.");
                    return true;
                }
            }
        }

        // 4. Heal Task 6 if needed (for patients with prescription)
        if ($missingId === '6' || ($targetTaskId === '7' && ($state['6'] ?? '') !== 'Sudah')) {
            $this->db->deleteTaskId($noRawat, '6');
            $this->sendFarmasi($kodebooking, $noRawat, $noResep);
            $t5Ts = strtotime($state['waktu_5'] ?? '');
            $waktu6Str = '';
            if ($t5Ts !== false) {
                $waktu6Str = date('Y-m-d H:i:s', $t5Ts + 180);
            }
            if (!empty($waktu6Str)) {
                $r6 = $this->sendTaskId($kodebooking, $noRawat, '6', $waktu6Str, $label, $jenisresep);
                if ($r6['ok']) {
                    $state['6'] = 'Sudah';
                    $state['waktu_6'] = $waktu6Str;
                    $this->log->info("[HEAL] {$noRawat}: ✓ TaskID 6 auto-healed on BPJS.");
                }
            }
        }

        if ((int)$targetTaskId >= 4) {
            for ($i = 1; $i < (int)$targetTaskId; $i++) {
                $val = $state[(string)$i] ?? '';
                if ($val !== 'Sudah' && !($i === 2 && $val === 'Bypass')) {
                    return false;
                }
            }
            return true;
        }

        if ($targetTaskId === '3') {
            return ($state['1'] ?? '') === 'Sudah'
                && (($state['2'] ?? '') === 'Sudah' || ($state['2'] ?? '') === 'Bypass');
        }

        return (($state['3'] ?? '') === 'Sudah');
    }

    /**
     * Generate inferred timing for a task using Box-Muller normal distribution
     * and send it to the BPJS API.
     */
    private function inferAndSendRobotTask(
        string $kodebooking,
        string $noRawat,
        string $taskId,
        string $prevWaktu,
        bool   $isRacikan,
        string $label,
        string $jenisresep = 'Tidak ada'
    ): ?string {
        $robotTime = RobotInference::infer($taskId, $prevWaktu, $isRacikan, $this->config->robotRanges);
        if (empty($robotTime)) {
            $this->log->debug("[{$label}] {$noRawat} TaskID {$taskId}: robot gates not satisfied — skip");
            return null;
        }

        $r = $this->sendTaskId($kodebooking, $noRawat, $taskId, $robotTime, $label, $jenisresep);
        if ($r['ok']) {
            // Fix #8: Track this send so syncTaskStateFromBpjs won't prune it
            if (!isset($this->sentThisCycle[$noRawat])) {
                $this->sentThisCycle[$noRawat] = [];
            }
            $this->sentThisCycle[$noRawat][$taskId] = true;
        }
        if ($r['reason'] === 'preceding_tasks_missing') {
            if ($this->healMissingPrecedingTasksOnDemand($kodebooking, $noRawat, $prevWaktu, $label, $jenisresep)) {
                $r = $this->sendTaskId($kodebooking, $noRawat, $taskId, $robotTime, $label, $jenisresep);
                if ($r['ok']) {
                    if (!isset($this->sentThisCycle[$noRawat])) {
                        $this->sentThisCycle[$noRawat] = [];
                    }
                    $this->sentThisCycle[$noRawat][$taskId] = true;
                }
            }
        }
        return $r['ok'] ? $robotTime : null;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Send a single task ID update to BPJS.
     * Matches Java pattern: INSERT → API call → DELETE on failure.
     *
     * @return array{ok: bool, reason: string} 'ok'=accepted, 'reason'=failure type
     *   reason: 'accepted', 'already_in_db', 'invalid_waktu', 'time_order' (BPJS time rejection), 'api_error'
     */
    private function sendTaskId(
        string $kodebooking,
        string $noRawat,
        string $taskId,
        string $waktuStr,
        string $label,
        string $jenisresep = 'Tidak ada',
        bool   $isRepeat = false
    ): array {
        // Step 1: Insert into DB (idempotency — Java: menyimpantf2)
        if (!$isRepeat) {
            if (!$this->db->insertTaskId($noRawat, $taskId, $waktuStr)) {
                $this->log->debug("[{$label}] {$noRawat} TaskID {$taskId}: already in DB — skip");
                $this->skipCount++;
                return ['ok' => false, 'reason' => 'already_in_db'];
            }
        }

        // Step 2: Convert to epoch ms (Java: parsedDate.getTime())
        $waktuMs = RobotInference::toEpochMs($waktuStr);
        if ($waktuMs === null) {
            $this->log->warning("[{$label}] {$noRawat} TaskID {$taskId}: invalid waktu '{$waktuStr}' — rollback");
            if (!$isRepeat) {
                $this->db->deleteTaskId($noRawat, $taskId);
            }
            $this->failCount++;
            return ['ok' => false, 'reason' => 'invalid_waktu'];
        }

        // Step 3: Send to BPJS
        $this->log->info("[{$label}] {$noRawat} TaskID {$taskId}" . ($isRepeat ? ' (repeat)' : '') . ": SEND waktu={$waktuMs} ({$waktuStr}) jenisresep={$jenisresep}");
        $result = $this->api->updateWaktu($kodebooking, $taskId, $waktuMs, $jenisresep);

        if ($result['success']) {
            $this->log->info("[{$label}] {$noRawat} TaskID {$taskId}" . ($isRepeat ? ' (repeat)' : '') . ": ✓ accepted");
            if ($isRepeat) {
                $this->db->updateTaskIdWaktu($noRawat, $taskId, $waktuStr);
            }
            if (!isset($this->sentThisCycle[$noRawat])) {
                $this->sentThisCycle[$noRawat] = [];
            }
            $this->sentThisCycle[$noRawat][$taskId] = true;
            $this->successCount++;
            return ['ok' => true, 'reason' => 'accepted'];
        }

        // Step 4: Rollback on failure
        if (!$isRepeat) {
            $this->db->deleteTaskId($noRawat, $taskId);
        }
        $msg = $result['message'] ?? '';
        $code = $result['code'] ?? '';
        $msgLower = strtolower($msg);

        // Detect if visit is cancelled/aborted (Task 99) on BPJS side
        if (str_contains($msgLower, 'taskid terakhir 99') || str_contains($msgLower, 'task id terakhir 99')) {
            $this->log->warning("[{$label}] {$noRawat} TaskID {$taskId}: BPJS reported Task 99 (Cancelled) — saving Task 99 locally to stop future retries.");
            $this->db->insertTaskId($noRawat, '99', date('Y-m-d H:i:s'));
            $this->failCount++;
            return ['ok' => false, 'reason' => 'cancelled_on_bpjs'];
        }

        // Detect explicit BPJS timestamp date/order rejections before generic 'tidak valid' check
        if (str_contains($msgLower, 'waktu tidak valid') || str_contains($msgLower, 'tanggal pelayanan')) {
            $this->log->warning("[{$label}] {$noRawat} TaskID {$taskId}: ✗ {$code} — {$msg} (rolled back, reason=invalid_waktu)");
            $this->failCount++;
            return ['ok' => false, 'reason' => 'invalid_waktu', 'missing_taskid' => null, 'message' => $msg];
        }

        // 1. Detect BPJS rejections due to missing preceding tasks or invalid task state FIRST.
        // MUST evaluate before auto-heal so that rejection messages such as:
        // "TaskId=4 tidak valid / TaskId sebelumnya belum terkirim"
        // are NEVER misclassified as auto-heal.
        $isPrecedingMissing = (
            str_contains($msgLower, 'belum terkirim') ||
            str_contains($msgLower, 'sebelumnya belum') ||
            str_contains($msgLower, 'belum ada') ||
            str_contains($msgLower, 'tidak valid')
        );

        if ($isPrecedingMissing) {
            $missingTaskId = null;
            if (self::isTask2DemandedError($msg)) {
                $missingTaskId = '2';
            } elseif (preg_match('/(?:sebelumnya\s+)?task\s*id\s*=?\s*(\d+)/i', $msg, $matches)) {
                $missingTaskId = $matches[1];
            }
            if ($taskId === '2' && (str_contains($msgLower, 'taskid=2 tidak valid') || str_contains($msgLower, 'task id=2 tidak valid'))) {
                $this->log->info("[{$label}] {$noRawat} TaskID 2: BPJS reported Task 2 not valid for this booking — classifying as task2_not_valid");
                $this->failCount++;
                return ['ok' => false, 'reason' => 'task2_not_valid', 'missing_taskid' => null, 'message' => $msg];
            }
            $this->log->warning("[{$label}] {$noRawat} TaskID {$taskId}: ✗ {$code} — {$msg} (rolled back, reason=preceding_tasks_missing)");
            $this->failCount++;
            return ['ok' => false, 'reason' => 'preceding_tasks_missing', 'missing_taskid' => $missingTaskId, 'message' => $msg];
        }

        // 2. Detect if BPJS reports a later task was already reached (e.g. "TaskId terakhir 7" or "TaskId terakhir 5")
        // Strictened regex: Must explicitly contain 'terakhir'
        if (preg_match('/(?:task\s*id|taskid)\s+terakhir\s+(\d+)/i', $msg, $mTerakhir)) {
            $lastCompletedTaskId = (int) $mTerakhir[1];
            if ($lastCompletedTaskId >= (int) $taskId && $lastCompletedTaskId <= 7) {
                $this->log->info("[AUTO-HEAL] [{$label}] {$noRawat}: BPJS reported TaskId {$lastCompletedTaskId} already reached. Synchronizing Tasks 1..{$lastCompletedTaskId} to local DB.");
                $baseTs = strtotime($waktuStr) ?: time();
                for ($i = 1; $i <= $lastCompletedTaskId; $i++) {
                    $taskTime = date('Y-m-d H:i:s', $baseTs - (($lastCompletedTaskId - $i) * 180));
                    $this->db->insertTaskId($noRawat, (string) $i, $taskTime);
                    if (!isset($this->sentThisCycle[$noRawat])) {
                        $this->sentThisCycle[$noRawat] = [];
                    }
                    $this->sentThisCycle[$noRawat][(string) $i] = true;
                }
                $this->successCount++;
                return ['ok' => true, 'reason' => 'already_completed_on_bpjs', 'last_taskid' => $lastCompletedTaskId];
            }
        }

        // 3. Detect if BPJS reports this exact task already exists (e.g. "TaskId=3 sudah ada")
        if (preg_match('/(?:task\s*id|taskid)\s*=?\s*(\d+)\s+sudah\s+ada/i', $msg, $mSudahAda)) {
            $existingTaskId = (int) $mSudahAda[1];
            if ($existingTaskId === (int) $taskId) {
                $this->log->info("[AUTO-HEAL] [{$label}] {$noRawat}: BPJS reported TaskId {$taskId} already exists. Marking as completed locally.");
                $this->db->insertTaskId($noRawat, (string) $taskId, $waktuStr);
                if (!isset($this->sentThisCycle[$noRawat])) {
                    $this->sentThisCycle[$noRawat] = [];
                }
                $this->sentThisCycle[$noRawat][(string) $taskId] = true;
                $this->successCount++;
                return ['ok' => true, 'reason' => 'already_completed_on_bpjs', 'last_taskid' => $lastCompletedTaskId];
            }
        }

        // 4. Other rejections: booking_not_found, time_order, api_error
        $isNotFound = (
            str_contains($msgLower, 'tidak ditemukan') ||
            str_contains($msgLower, 'tidak terdaftar') ||
            str_contains($msgLower, 'belum terdaftar') ||
            str_contains($msgLower, 'tidak ada') ||
            str_contains($msgLower, 'booking')
        );
        if ($isNotFound) {
            $reason = 'booking_not_found';
        } else {
            $isTimeOrder = (str_contains($msg, 'tidak boleh kurang') || str_contains($msg, 'waktu sebelumnya'));
            $reason = $isTimeOrder ? 'time_order' : 'api_error';
        }

        $this->log->warning("[{$label}] {$noRawat} TaskID {$taskId}: ✗ {$code} — {$msg} (rolled back, reason={$reason})");
        $this->failCount++;
        return ['ok' => false, 'reason' => $reason, 'missing_taskid' => null];
    }

    /**
     * Send /antrean/farmasi/add for a patient.
     */
    private function sendFarmasi(string $kodebooking, string $noRawat, string $noResep): void
    {
        if (isset($this->farmasiSent[$noRawat])) return;

        if (empty($noResep)) {
            $this->log->debug("[FARMASI] {$noRawat}: no resep — skip farmasi");
            return;
        }

        $jenisResep = $this->db->fetchResepType($noResep);
        $payload    = PayloadBuilder::farmasi($kodebooking, $noResep, $jenisResep);

        $this->log->info("[FARMASI] {$noRawat}: SEND /antrean/farmasi/add (resep: {$noResep})");
        $result = $this->api->addFarmasiAntrean($payload);

        $this->farmasiSent[$noRawat] = true;

        $code = (string) ($result['code'] ?? '');
        $msg  = (string) ($result['message'] ?? '');
        $isFarmasiSuccess = $result['success'] || $code === '208' || ($code === '201' && str_contains(strtolower($msg), 'sudah ada'));

        if ($isFarmasiSuccess) {
            $this->log->info("[FARMASI] {$noRawat}: ✓ accepted (code={$code})");
        } else {
            $this->log->warning("[FARMASI] {$noRawat}: ✗ {$code} — {$msg}");
        }
    }

    /**
     * Synchronize task state from BPJS (/antrean/getlisttask) to the local database.
     * This handles cases where tasks were already sent to BPJS by other apps/portals,
     * but are missing in the local referensi_mobilejkn_bpjs_taskid table.
     */
    private function syncTaskStateFromBpjs(string $kodebooking, string $noRawat, array &$state, string $label, string $bpjsStatus = '', string $noResep = ''): array
    {
        $res  = $this->api->getListTask($kodebooking);
        $code = (string) ($res['code'] ?? '');
        $msg  = (string) ($res['message'] ?? '');

        // If BPJS returns 204 No Content or message is "No Content", BPJS has 0 tasks recorded for this booking
        $tasks = [];
        if (!empty($res['success']) && isset($res['data']) && is_array($res['data'])) {
            $tasks = $res['data'];
        } elseif ($code === '204' || str_contains(strtolower($msg), 'no content')) {
            $tasks = []; // Valid response: BPJS has 0 tasks
        } else {
            // Unhandled network or API error, do not modify local state
            return [];
        }
        $bpjsTasks = [];
        foreach ($tasks as $t) {
            $tId = (string) ($t['taskid'] ?? '');
            if (!empty($tId)) {
                $bpjsTasks[$tId] = $t;
            }
        }

        $updatedLocal = false;

        // 1. Sync BPJS -> Local (Add missing tasks locally, heal corrupted, or correct mismatched timestamps)
        foreach ($bpjsTasks as $tId => $t) {
            $tId = (string) $tId;
            $currentWaktu = (($state[$tId] ?? '') === 'Sudah') ? ($state['waktu_' . $tId] ?? '') : '';

            $waktuStr = '';
            if (!empty($t['wakturs'])) {
                $waktuStr = $this->parseBpjsDatetime((string) $t['wakturs']) ?? '';
            }
            if (empty($waktuStr) && !empty($t['waktu'])) {
                if (is_numeric($t['waktu'])) {
                    // Fallback to epoch milliseconds
                    $waktuStr = date('Y-m-d H:i:s', (int) round($t['waktu'] / 1000));
                } else {
                    $waktuStr = $this->parseBpjsDatetime((string) $t['waktu']) ?? '';
                }
            }

            $isCorrupted = (($state[$tId] ?? '') === 'Sudah') && (empty($currentWaktu) || str_starts_with($currentWaktu, '0000'));
            $isMismatch  = (($state[$tId] ?? '') === 'Sudah') && !empty($waktuStr) && ($currentWaktu !== $waktuStr);

            if (($state[$tId] ?? '') !== 'Sudah' || $isCorrupted || $isMismatch) {
                if (!empty($waktuStr)) {
                    if ($isCorrupted || $isMismatch) {
                        $this->db->deleteTaskId($noRawat, $tId);
                        $this->log->info("[{$label}] {$noRawat} TaskID {$tId}: corrected/aligned datetime in DB (old: '{$currentWaktu}', new: '{$waktuStr}')");
                    }
                    if ($this->db->insertTaskId($noRawat, $tId, $waktuStr)) {
                        if (!$isCorrupted && !$isMismatch) {
                            $this->log->info("[{$label}] {$noRawat} TaskID {$tId}: auto-synced from BPJS (waktu: {$waktuStr})");
                        }
                        $updatedLocal = true;
                    }
                }
            }
        }

        // Terminal Guard: If BPJS already reached Task 7, synchronize all preceding milestones locally
        // and never prune local tasks. BPJS permanently blocks inserting older tasks once Task 7 is registered.
        $bpjsHasTerminal = isset($bpjsTasks['7'])
            || isset($bpjsTasks['99'])
            || ($bpjsStatus === 'Selesai dilayani')
            || (isset($bpjsTasks['5']) && empty($noResep) && $this->config->skipFarmasiNoResep);
        if (isset($bpjsTasks['7'])) {
            $rawWaktu7 = $bpjsTasks['7']['wakturs'] ?? ($bpjsTasks['7']['waktu'] ?? '');
            $baseTs = 0;
            if (is_numeric($rawWaktu7)) {
                $baseTs = (int) round($rawWaktu7 / 1000);
            } elseif (!empty($rawWaktu7)) {
                $parsed = $this->parseBpjsDatetime((string) $rawWaktu7);
                $baseTs = $parsed ? strtotime($parsed) : strtotime((string) $rawWaktu7);
            }
            if (!$baseTs) {
                $baseTs = time();
            }
            for ($i = 1; $i <= 6; $i++) {
                $tId = (string) $i;
                if (($state[$tId] ?? '') !== 'Sudah') {
                    $taskTime = date('Y-m-d H:i:s', $baseTs - ((7 - $i) * 180));
                    $this->db->insertTaskId($noRawat, $tId, $taskTime);
                    $updatedLocal = true;
                }
            }
        }

        if ($bpjsHasTerminal) {
            $this->log->debug("[{$label}] {$noRawat}: BPJS reached terminal task (7 or 99) — preserving local tasks to avoid flapping loop");
        } else {
            // 2. Sync Local -> BPJS (Prune local tasks that BPJS does NOT have)
            foreach (['1', '2', '3', '4', '5', '6', '7', '99'] as $tId) {
                if (!self::shouldPruneLocalTask($tId, $bpjsTasks)) {
                    continue;
                }
                if (($state[$tId] ?? '') === 'Sudah' && !isset($bpjsTasks[$tId])) {
                    // Guard: don't prune tasks we just successfully sent this cycle
                    if (isset($this->sentThisCycle[$noRawat][$tId])) {
                        $this->log->debug("[{$label}] {$noRawat} TaskID {$tId}: recently sent this cycle, not pruning (BPJS may still be indexing)");
                        continue;
                    }
                    $this->log->warning("[{$label}] {$noRawat} TaskID {$tId}: local DB has 'Sudah' but BPJS doesn't — pruning local state to trigger recovery");
                    $this->db->deleteTaskId($noRawat, $tId);
                    $updatedLocal = true;
                }
            }
        }

        // If we updated local records, reload the state array so the task chain has the latest data
        if ($updatedLocal) {
            $state = $this->db->loadTaskState($noRawat);
        }

        return $bpjsTasks;
    }

    /**
     * Safely parse BPJS datetime formats (d-m-Y H:i:s or Y-m-d H:i:s)
     * and normalize to standard Y-m-d H:i:s.
     */
    private static function parseBpjsDatetime(string $waktuStr): ?string
    {
        $waktuClean = trim(str_replace([' WIB', ' WITA', ' WIT'], '', $waktuStr));
        if (empty($waktuClean)) {
            return null;
        }

        // Try Y-m-d H:i:s
        $dt = \DateTime::createFromFormat('Y-m-d H:i:s', $waktuClean);
        if ($dt && $dt->format('Y-m-d H:i:s') === $waktuClean) {
            return $waktuClean;
        }

        // Try d-m-Y H:i:s
        $dt2 = \DateTime::createFromFormat('d-m-Y H:i:s', $waktuClean);
        if ($dt2 && $dt2->format('d-m-Y H:i:s') === $waktuClean) {
            return $dt2->format('Y-m-d H:i:s');
        }

        // Fallback to strtotime
        $ts = strtotime($waktuClean);
        if ($ts !== false) {
            return date('Y-m-d H:i:s', $ts);
        }

        return null;
    }



    /**
     * Heal missing Task 1 and Task 2 on-demand when a later task is rejected by BPJS.
     */
    private function healMissingPrecedingTasksOnDemand(string $kodebooking, string $noRawat, string $waktu3Str, string $label, string $jenisresep): bool
    {
        if (empty($waktu3Str)) {
            return false;
        }

        $t3Ts = strtotime($waktu3Str);
        if ($t3Ts === false) {
            return false;
        }

        $this->log->info("[{$label}] {$noRawat}: healing missing preceding tasks (Task 1 & 2) on-demand using Task 3 time '{$waktu3Str}'");

        // Send Task 1
        $waktu1Str = date('Y-m-d H:i:s', $t3Ts - 1800); // 30 minutes before Task 3
        $waktu1Ms = $t3Ts * 1000 - 1800000;
        $this->log->info("[{$label}] {$noRawat} TaskID 1: sending on-demand waktu={$waktu1Ms} ({$waktu1Str})");

        // Save locally first
        $this->db->insertTaskId($noRawat, '1', $waktu1Str);
        $res1 = $this->api->updateWaktu($kodebooking, '1', $waktu1Ms, $jenisresep);
        if ($res1['success']) {
            $this->log->info("[{$label}] {$noRawat} TaskID 1: ✓ healed successfully");
        } else {
            $this->log->warning("[{$label}] {$noRawat} TaskID 1: ✗ failed to heal ({$res1['code']}): {$res1['message']}");
            $this->db->deleteTaskId($noRawat, '1');
            return false; // If Task 1 fails, we cannot proceed
        }

        // Send Task 2
        $waktu2Str = date('Y-m-d H:i:s', $t3Ts - 900); // 15 minutes before Task 3
        $waktu2Ms = $t3Ts * 1000 - 900000;
        $this->log->info("[{$label}] {$noRawat} TaskID 2: sending on-demand waktu={$waktu2Ms} ({$waktu2Str})");

        // Save locally first
        $this->db->insertTaskId($noRawat, '2', $waktu2Str);
        $res2 = $this->api->updateWaktu($kodebooking, '2', $waktu2Ms, $jenisresep);
        if (!$res2['success']) {
            $this->log->warning("[{$label}] {$noRawat} TaskID 2: ✗ failed to heal ({$res2['code']}): {$res2['message']}");
            $this->db->deleteTaskId($noRawat, '2');
            return false;
        }
        $this->log->info("[{$label}] {$noRawat} TaskID 2: ✓ healed successfully");

        // Resend Task 3 to BPJS to advance the state machine back to Task 3
        $this->log->info("[{$label}] {$noRawat} TaskID 3: resending to BPJS to advance state machine after healing");
        $res3 = $this->api->updateWaktu($kodebooking, '3', $t3Ts * 1000, $jenisresep);
        if ($res3['success']) {
            $this->log->info("[{$label}] {$noRawat} TaskID 3: ✓ resent successfully");
            return true;
        } else {
            $this->log->warning("[{$label}] {$noRawat} TaskID 3: ✗ failed to resend ({$res3['code']}): {$res3['message']}");
            return false;
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 5: Unsent SEP Recovery (Fix #4 — from ANTROL-ROBOT.JAVA)
    // Matches Java ANTROL-ROBOT.JAVA lines 1233-1769
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Process BPJS patients who have a SEP in bridging_sep but zero taskid records.
     * This is the safety net for patients completely missed by Blocks 1-4.
     * Dynamically creates bookings and runs the full task chain.
     */
    private function processUnsentSepPatients(string $dateFrom, string $dateTo): void
    {
        $this->log->info("──────────────────────────────────────────────────────────────");
        $this->log->info("[BLOCK 5] Processing unsent SEP patients (safety net)...");

        try {
            $patients = $this->db->fetchUnsentSepPatients($dateFrom, $dateTo);
        } catch (\PDOException $e) {
            $this->log->error("[BLOCK 5] DB query failed: " . $e->getMessage());
            $this->failCount++;
            return;
        }

        $total = count($patients);
        if ($total === 0) {
            $this->log->info("[BLOCK 5] No unsent SEP patients found.");
            return;
        }
        $this->log->info("[BLOCK 5] Found {$total} unsent SEP patient(s) — full recovery needed.");

        // Eager Load ALL dictionaries (same pattern as Block 4)
        $dokterDict  = $this->db->fetchAllDokterBpjsMappings();
        $poliDict    = $this->db->fetchAllPoliBpjsMappings();
        $jadwalDict  = $this->db->fetchAllJadwal();

        $noRawats     = array_column($patients, 'no_rawat');
        $batchContext = $this->loadBatchClinicalContext($noRawats);
        $taskStates   = $batchContext['taskStates'];
        $noResepMap   = $batchContext['noResepMap'];
        $racikanSet   = $batchContext['racikanSet'];

        foreach ($patients as $idx => $p) {
            $noRawat     = $p['no_rawat'];
            $kodebooking = $noRawat; // Java uses no_rawat as kodebooking for unsent SEP
            $this->log->info("[BLOCK 5] ── Patient " . ($idx + 1) . "/{$total}: {$noRawat} ──");

            // Check throttle for recurring HFIS / rujukan errors
            if (isset($this->failedAddThrottle[$noRawat])) {
                $throttled = $this->failedAddThrottle[$noRawat];
                if (time() - $throttled['time'] < 1800) {
                    $this->log->debug("[BLOCK 5] {$noRawat}: temporarily throttled (previously failed: {$throttled['reason']}) — skipping retry until throttle expires");
                    continue;
                }
            }

            // Check for missing master data from LEFT JOIN (BUG-D: zero patient loss)
            if (empty($p['nm_dokter']) || empty($p['nm_poli']) || empty($p['no_ktp']) || empty($p['no_peserta'])) {
                $this->log->warning("[BLOCK 5] {$noRawat}: missing master data (nm_dokter='{$p['nm_dokter']}', nm_poli='{$p['nm_poli']}', no_ktp='{$p['no_ktp']}', no_peserta='{$p['no_peserta']}') — patient fetched but needs manual review");
            }

            // BPJS mapping lookup from pre-loaded dictionaries
            // Checked BEFORE lookupJadwal to cleanly skip unmapped polyclinics/doctors
            $dokterBpjs = $dokterDict[$p['kd_dokter']] ?? '';
            $poliBpjs   = $poliDict[$p['kd_poli']] ?? '';
            if (empty($dokterBpjs) || empty($poliBpjs)) {
                $this->log->debug("[BLOCK 5] {$noRawat}: unmapped polyclinic ({$p['kd_poli']}) or doctor ({$p['kd_dokter']}) in BPJS — skipping");
                continue;
            }

            // Resolve jadwal with dynamic fallback (never skip due to missing schedule)
            $hari   = $this->db->hariForDate($p['tgl_registrasi']);
            $jamReg = $p['jam_reg'] ?? '08:00:00';
            $jadwal = MobileJknDatabase::fetchJadwalWithFallback($jadwalDict, $hari, $p['kd_dokter'], $p['kd_poli'], $jamReg);

            $p['jam_mulai']      = $jadwal['jam_mulai'];
            $p['jam_selesai']    = $jadwal['jam_selesai'];
            $p['kuota']          = $jadwal['kuota'];
            $p['kd_dokter_bpjs'] = $dokterBpjs;
            $p['kd_poli_bpjs']   = $poliBpjs;

            // Clean up any stale records if no_rawat was recycled after previous patient cancellation/deletion
            if ($this->db->purgeStalePatientRecords($noRawat, $p['no_rkm_medis'] ?? '')) {
                $taskStates[$noRawat] = ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];
            }

            // Resolve kodebooking matching index.php (unified MAX+1 sequence when formatOnsiteKodebooking=true)
            $kodebooking = $this->db->fetchOrGenerateNobooking($p, $this->config->formatOnsiteKodebooking);

            // Load pre-fetched state, prescription, racikan, mutasi berkas
            $state    = $taskStates[$noRawat] ?? ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];
            $noResep  = $noResepMap[$noRawat] ?? '';
            $isRacikan = isset($racikanSet[$noResep]);

            $nomorRef = $this->db->fetchNomorReferensi($noRawat);

            // ── Step 1: Pre-lookup in BPJS date list (Always check for ANY unsent SEP patient) ──
            $existingBpjs = $this->findMatchingBpjsBooking($p, $nomorRef, false, true);
            if ($existingBpjs && !empty($existingBpjs['kodebooking']) && $this->db->isBookingOwnedByActiveVisit((string) $existingBpjs['kodebooking'], $noRawat)) {
                $this->log->debug("[BLOCK 5] {$noRawat}: matched BPJS booking {$existingBpjs['kodebooking']} belongs to another active visit — treating as new visit");
                $existingBpjs = null;
            }
            if ($existingBpjs && !empty($existingBpjs['kodebooking'])) {
                $bpjsKodebooking = (string) $existingBpjs['kodebooking'];
                $this->log->info("[BLOCK 5] {$noRawat}: recovered existing BPJS booking {$bpjsKodebooking} for norm {$p['no_rkm_medis']} (skipped /antrean/add)");
                $this->db->saveToReferensiMobileJkn($p, $bpjsKodebooking, $nomorRef);
                $kodebooking = $bpjsKodebooking;
                $this->successCount++;
            } else {
                // If not found in BPJS date list and Task 3 has not been sent locally, send /antrean/add
                if (($state['3'] ?? '') === '') {
                    $payload  = PayloadBuilder::onsitePatient($p, true, $nomorRef, $kodebooking, $this->config->nomorantreanFormat);
                    $this->log->info("[BLOCK 5] {$noRawat} (kodebooking={$kodebooking}): SEND /antrean/add (jenispasien=JKN)");
                    $addResult = $this->api->addAntrean($payload);
                    $addCode   = $addResult['code'] ?? '';
                    if ($addResult['success'] || $addCode === '208') {
                        $this->db->saveToReferensiMobileJkn($p, $kodebooking, $nomorRef);
                        $this->log->info("[BLOCK 5] {$noRawat}: ✓ /antrean/add accepted (code={$addCode})");
                        $this->successCount++;
                    } else {
                        // Check if error is due to SEP already issued externally
                        if (self::isSepExternalError($addResult['message'] ?? '')) {
                            if ($this->recoverExternalSepBooking($p, $kodebooking, $nomorRef, 'BLOCK 5')) {
                                $this->successCount++;
                            } else {
                                $this->log->warning("[BLOCK 5] {$noRawat}: [SKIP-SEP-EXT] SEP External Exist ({$addCode}) — {$addResult['message']}");
                                $this->db->markBookingAsFailed($p, $kodebooking, $nomorRef);
                                $this->failCount++;
                                continue;
                            }
                        } else {
                            // Layer 2: Regex extraction from error message
                            $recoveredKb = $this->extractKodebookingFromError($addResult['message'] ?? '');
                            if (!empty($recoveredKb)) {
                                $this->log->info("[BLOCK 5] {$noRawat}: recovered existing BPJS booking {$recoveredKb} from rejection message. Saving to DB.");
                                $this->db->saveToReferensiMobileJkn($p, $recoveredKb, $nomorRef);
                                $kodebooking = $recoveredKb;
                                $this->successCount++;
                            } else {
                                $errMsg = $addResult['message'] ?? 'Unknown error';
                                if (self::isThrottledAddError($errMsg)) {
                                    $this->failedAddThrottle[$noRawat] = [
                                        'time' => time(),
                                        'reason' => $errMsg
                                    ];
                                    $this->log->warning("[BLOCK 5] {$noRawat}: [THROTTLED-HFIS] {$errMsg} — throttling retries for 30 minutes");
                                }
                                $this->log->warning("[BLOCK 5] {$noRawat}: ✗ /antrean/add failed ({$addCode}) — {$errMsg}");
                                $this->db->deleteReferensiMobileJkn($noRawat, $kodebooking);
                                $this->failCount++;
                                continue; // Skip task chain because booking was not accepted on BPJS
                            }
                        }
                    }
                }
            }

            if (empty($p['validasi'])) {
                $savedRef = $this->db->fetchBookingByNoRawat($noRawat, $p['no_rkm_medis'] ?? '');
                if ($savedRef) {
                    $p['validasi'] = $savedRef['validasi'] ?? '';
                    $p['status']   = $savedRef['status'] ?? ($p['status'] ?? '');
                }
            }

            $realEvents = $this->buildRealEventsForPatient($noRawat, $batchContext);

            // Run the task chain
            $this->processTaskChain($kodebooking, $noRawat, $p, $state, $jadwal, 'BLOCK 5', true, $noResep, $isRacikan, $realEvents, $existingBpjs['status'] ?? '');
        }
    }

    // ═══════════════════════════════════════════════════════════════════════
    // BPJS Date Reconciliation & Multi-Key Matching Helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Get and cache BPJS queue registrations for a date via GET /antrean/pendaftaran/tanggal/{tanggal}.
     * @return array<int, array>
     */
    private function getBpjsBookingsForDate(string $tanggal): array
    {
        if (!isset($this->bpjsDateCache[$tanggal])) {
            $res = $this->api->getAntreanPendaftaranTanggal($tanggal);
            if ($res['success'] && is_array($res['data'])) {
                $this->bpjsDateCache[$tanggal] = $res['data'];
            } else {
                $this->bpjsDateCache[$tanggal] = [];
            }
        }
        return $this->bpjsDateCache[$tanggal];
    }

    /**
     * Find matching existing BPJS booking for a patient record on the same date.
     * Strict matching hierarchy:
     *  1. Exact Medical Record (norm) + Date (tanggal) + Masked NIK/Card Match
     *  2. Polyclinic (kodepoli == kd_poli_bpjs)
     *  3. Doctor (kodedokter == kd_dokter_bpjs)
     *  4. Queue Number (angkaantrean == no_reg) or Reference (nomorreferensi == nomorRef)
     */
    private function findMatchingBpjsBooking(array $patient, string $nomorRef = '', bool $includeCancelled = false, bool $strictPoli = false): ?array
    {
        $tgl = !empty($patient['tanggalperiksa']) ? $patient['tanggalperiksa'] : ($patient['tgl_registrasi'] ?? '');
        if (empty($tgl)) return null;

        $list = $this->getBpjsBookingsForDate($tgl);
        if (empty($list) && !empty($patient['tgl_registrasi']) && $patient['tgl_registrasi'] !== $tgl) {
            $list = $this->getBpjsBookingsForDate($patient['tgl_registrasi']);
        }
        if (empty($list)) return null;

        $simrsNorm = trim((string)($patient['no_rkm_medis'] ?? ''));
        if ($simrsNorm === '') return null;

        $simrsPoli   = (string)($patient['kd_poli_bpjs'] ?? '');
        $simrsDokter = (int)($patient['kd_dokter_bpjs'] ?? 0);
        $simrsNoReg  = (int)($patient['no_reg'] ?? 0);
        $simrsNik    = trim((string)($patient['no_ktp'] ?? ''));
        $simrsKartu  = trim((string)($patient['no_peserta'] ?? ''));
        $noRawat     = trim((string)($patient['no_rawat'] ?? ''));
        $noBooking   = trim((string)($patient['nobooking'] ?? ''));

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 1: Mandatory Patient Identity Pre-Filter (Norm + NIK + Kartu)
        // A booking on BPJS must NEVER match a different patient's medical record.
        // ═══════════════════════════════════════════════════════════════════════
        $candidates = [];
        foreach ($list as $item) {
            // Skip cancelled entries unless searching for cancellations
            if (!$includeCancelled && ($item['status'] ?? '') === 'Batal') {
                continue;
            }

            // Step 1: Exact norm match (mandatory invariant across all matching)
            $bpjsNorm = trim((string)($item['norekammedis'] ?? ''));
            if ($bpjsNorm !== $simrsNorm) {
                continue;
            }

            // Check Card / NIK consistency with masking support (e.g. "35************01")
            $bpjsKartu = trim((string)($item['nokapst'] ?? ''));
            $bpjsNik   = trim((string)($item['nik'] ?? ''));
            if (!self::isMaskedIdentityMatch($simrsKartu, $bpjsKartu)) {
                continue;
            }
            if (!self::isMaskedIdentityMatch($simrsNik, $bpjsNik)) {
                continue;
            }

            $candidates[] = $item;
        }

        if (empty($candidates)) {
            return null;
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 2: Direct Exact Match on Kodebooking / No. Rawat (for THIS patient)
        // Always evaluated BEFORE single-candidate shortcut or polyclinic filters.
        // ═══════════════════════════════════════════════════════════════════════
        foreach ($candidates as $c) {
            $bpjsKb = trim((string)($c['kodebooking'] ?? ''));
            // Exact match for bridging booking (created with full no_rawat with slashes)
            if (!empty($noRawat) && $bpjsKb === $noRawat) {
                return $c;
            }
            // Exact match for mobile JKN / onsite booking
            if (!empty($noBooking) && $bpjsKb === $noBooking) {
                return $c;
            }
        }

        // If only 1 match found for this norm on this date and not strictPoli, return it
        if (count($candidates) === 1 && !$strictPoli) {
            return $candidates[0];
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 3: Filter by Poliklinik
        // ═══════════════════════════════════════════════════════════════════════
        $poliMatches = [];
        foreach ($candidates as $c) {
            if ($simrsPoli !== '' && ($c['kodepoli'] ?? '') === $simrsPoli) {
                $poliMatches[] = $c;
            }
        }
        if ($strictPoli) {
            if (empty($poliMatches)) {
                return null;
            }
            if (count($poliMatches) === 1) {
                $candDokter = (int) ($poliMatches[0]['kodedokter'] ?? 0);
                if ($simrsDokter > 0 && $candDokter > 0 && $candDokter !== $simrsDokter) {
                    return null;
                }
                return $poliMatches[0];
            }
            $candidates = $poliMatches;
        } else {
            if (count($poliMatches) === 1) {
                return $poliMatches[0];
            }
            if (count($poliMatches) > 1) {
                $candidates = $poliMatches;
            }
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 4: Filter by Doctor
        // ═══════════════════════════════════════════════════════════════════════
        $dokterMatches = [];
        foreach ($candidates as $c) {
            if ($simrsDokter > 0 && (int)($c['kodedokter'] ?? 0) === $simrsDokter) {
                $dokterMatches[] = $c;
            }
        }
        if ($strictPoli && $simrsDokter > 0 && empty($dokterMatches)) {
            return null;
        }
        if (count($dokterMatches) === 1) {
            return $dokterMatches[0];
        }
        if (count($dokterMatches) > 1) {
            $candidates = $dokterMatches;
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 5: Disambiguate by Queue Number (no_reg / angkaantrean)
        // ═══════════════════════════════════════════════════════════════════════
        if ($simrsNoReg > 0) {
            $regMatches = [];
            foreach ($candidates as $c) {
                $bpjsNoAntrean = 0;
                if (isset($c['angkaantrean']) && is_numeric($c['angkaantrean'])) {
                    $bpjsNoAntrean = (int) $c['angkaantrean'];
                } elseif (!empty($c['noantrean'])) {
                    if (preg_match('/(\d+)$/', (string)$c['noantrean'], $m)) {
                        $bpjsNoAntrean = (int) $m[1];
                    } else {
                        $bpjsNoAntrean = (int) $c['noantrean'];
                    }
                }

                if ($bpjsNoAntrean === $simrsNoReg) {
                    $regMatches[] = $c;
                }
            }

            if (count($regMatches) === 1) {
                return $regMatches[0];
            }
            if (count($regMatches) > 1) {
                $candidates = $regMatches;
            }
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 6: Filter by Nomor Referensi (SEP / Surat Rujukan)
        // ═══════════════════════════════════════════════════════════════════════
        if ($nomorRef !== '') {
            $refMatches = [];
            foreach ($candidates as $c) {
                if (!empty($c['nomorreferensi']) && $c['nomorreferensi'] === $nomorRef) {
                    $refMatches[] = $c;
                }
            }
            if (count($refMatches) === 1) {
                return $refMatches[0];
            }
            if (count($refMatches) > 1) {
                $candidates = $refMatches;
            }
        }

        // ═══════════════════════════════════════════════════════════════════════
        // Priority 7: Tie-Breaker by Recency (Latest createdtime)
        // ═══════════════════════════════════════════════════════════════════════
        usort($candidates, function ($a, $b) {
            $tA = (int) ($a['createdtime'] ?? 0);
            $tB = (int) ($b['createdtime'] ?? 0);
            return $tB <=> $tA; // DESC
        });

        return $candidates[0] ?? null;
    }

    /**
     * Resolve a safe monotonic Task 99 timestamp on the queue's service date.
     * Ensures timestamp > latest BPJS/local task (preventing time_order after Task 4)
     * and keeps the date aligned with $serviceDate (clamped at 23:59:59 or $nowTs).
     *
     * @param array<string|int, mixed> $bpjsTasks
     * @param array<string, string>    $localState
     */
    public static function resolveSafeCancelTimestamp(
        string $serviceDate,
        string $candidateWaktu,
        array  $bpjsTasks = [],
        array  $localState = [],
        ?int   $nowTs = null
    ): string {
        $now = $nowTs ?? time();
        $cleanDate = trim($serviceDate);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $cleanDate)) {
            $candParsed = strtotime($candidateWaktu);
            $cleanDate  = ($candParsed !== false) ? date('Y-m-d', $candParsed) : date('Y-m-d', $now);
        }

        $dayStart = strtotime("{$cleanDate} 00:00:00") ?: $now;
        $dayEnd   = strtotime("{$cleanDate} 23:59:59") ?: $dayStart;

        $maxTaskTs = 0;
        foreach ($bpjsTasks as $tId => $t) {
            if ((string) $tId === '99' || !is_array($t)) {
                continue;
            }
            foreach (['wakturs', 'waktu'] as $k) {
                $raw = $t[$k] ?? '';
                if (is_numeric($raw) && (float) $raw > 0) {
                    $ts = (int) round(((float) $raw) / 1000);
                    if ($ts > $maxTaskTs) {
                        $maxTaskTs = $ts;
                    }
                } elseif (is_string($raw) && trim($raw) !== '') {
                    $parsed = self::parseBpjsDatetime($raw);
                    $ts = $parsed ? strtotime($parsed) : false;
                    if ($ts !== false && $ts > $maxTaskTs) {
                        $maxTaskTs = $ts;
                    }
                }
            }
        }
        for ($i = 1; $i <= 7; $i++) {
            $w = $localState['waktu_' . $i] ?? '';
            if (!empty($w) && !str_starts_with($w, '0000')) {
                $ts = strtotime($w);
                if ($ts !== false && $ts > $maxTaskTs) {
                    $maxTaskTs = $ts;
                }
            }
        }

        $candTs = strtotime($candidateWaktu);
        if ($candTs === false || date('Y-m-d', $candTs) !== $cleanDate) {
            $timePart = ($candTs !== false) ? date('H:i:s', $candTs) : '12:00:00';
            $candTs   = strtotime("{$cleanDate} {$timePart}") ?: $dayStart;
        }

        $targetTs   = $candTs;
        $isToday    = (date('Y-m-d', $now) === $cleanDate);
        $upperBound = $isToday ? min($now, $dayEnd) : $dayEnd;

        if ($maxTaskTs > 0 && $targetTs <= $maxTaskTs) {
            $bumped   = $maxTaskTs + 60;
            $targetTs = ($isToday && $now > $bumped) ? $now : $bumped;
        }

        if ($targetTs > $upperBound) {
            if ($maxTaskTs > 0 && $upperBound > $maxTaskTs) {
                $targetTs = $upperBound;
            } elseif ($maxTaskTs > 0 && ($maxTaskTs + 1) <= $dayEnd) {
                $targetTs = $maxTaskTs + 1;
            } else {
                $targetTs = $upperBound;
            }
        }
        if ($targetTs < $dayStart) {
            $targetTs = $dayStart;
        }

        return date('Y-m-d H:i:s', $targetTs);
    }

    /**
     * Decide whether local Task 99 may be purged for an active SIMRS registration.
     * Never purge if BPJS already finalized cancellation (status=Batal or Task 99 exists).
     *
     * @param array<string, mixed> $bpjsTasks
     */
    public static function shouldPurgeLocalTask99(string $simrsStts, array $bpjsTasks, string $bpjsStatus = ''): bool
    {
        if ($simrsStts === 'Batal') {
            return false;
        }
        if ($bpjsStatus === 'Batal' || isset($bpjsTasks['99'])) {
            return false;
        }
        return true;
    }

    /**
     * Decide whether a stale local task ID may be pruned when missing from BPJS getListTask.
     * Once BPJS reaches Task 3+, keep Task 1/2 protected for Mobile JKN direct check-ins,
     * EXCEPT when Task 1 already exists on BPJS and Task 2 is missing (BPJS strictly demands Task 2).
     *
     * @param array<string, mixed> $bpjsTasks
     */
    public static function shouldPruneLocalTask(string $taskId, array $bpjsTasks): bool
    {
        $bpjsReachedTask3 = isset($bpjsTasks['3'])
            || isset($bpjsTasks['4'])
            || isset($bpjsTasks['5'])
            || isset($bpjsTasks['6']);

        if (!$bpjsReachedTask3) {
            return true;
        }
        if ($taskId === '1') {
            return false;
        }
        if ($taskId === '2') {
            return isset($bpjsTasks['1']) && !isset($bpjsTasks['2']);
        }
        return true;
    }

    /**
     * Extract existing kodebooking from BPJS rejection messages.
     * Examples:
     *   "Nomor Rujukan ... sudah digunakan pada kode booking 20260828000100"
     *   "Data antrean sudah ada dengan kode booking 20260828000100"
     */
    private function extractKodebookingFromError(string $message): ?string
    {
        if (preg_match('/(?:kode\s*booking|kodebooking)\s*[:=\s]?\s*([A-Za-z0-9\/\-_]+)/i', $message, $m)) {
            $kb = trim($m[1], " \t\n\r\0\x0B.,;:'\"()");
            return !empty($kb) ? $kb : null;
        }
        return null;
    }
}
