<?php
/**
 * Database — PDO wrapper for Mobile JKN Sync. Matches Java robot queries exactly.
 *
 * @author malifnasrulloh (converted from Java by Antigravity)
 */
declare(strict_types=1);

class MobileJknDatabase
{
    private PDO $pdo;
    private MobileJknConfig $config;
    private Logger          $log;
    private bool            $dryRun;

    /** @var array<string, int> In-memory tracking of last generated sequence number per date to prevent collisions */
    private array $lastGeneratedSeq = [];

    /** @var array<string, string> Map of no_rawat => cached generated nobooking to stabilize retries */
    private array $cachedGeneratedBookings = [];

    // Indonesian day-of-week map (ISO-8601: 1=Monday, 7=Sunday)
    private const HARI_MAP = [1=>'SENIN',2=>'SELASA',3=>'RABU',4=>'KAMIS',5=>'JUMAT',6=>'SABTU',7=>'AKHAD'];

    public function __construct(MobileJknConfig $config, Logger $log, bool $dryRun = false)
    {
        $this->config = $config;
        $this->log    = $log;
        $this->dryRun = $dryRun;
        $this->connect();
    }

    private function connect(): void
    {
        $dsn = sprintf('mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $this->config->dbHost, $this->config->dbPort, $this->config->dbName);
        $this->log->info("[DB] Connecting to {$this->config->dbHost}:{$this->config->dbPort}/{$this->config->dbName}...");
        $this->pdo = new PDO($dsn, $this->config->dbUser, $this->config->dbPass, [
            PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES   => false,
            PDO::MYSQL_ATTR_INIT_COMMAND => "SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci",
        ]);
        $this->log->info("[DB] Connection established.");
    }

    /**
     * Ensure the PDO connection is alive in long-running daemon mode; reconnect on 2006/2013 drops.
     */
    public function ensureConnected(): void
    {
        try {
            if (!isset($this->pdo)) {
                $this->connect();
                return;
            }
            $this->pdo->query('SELECT 1');
        } catch (\PDOException $e) {
            $msg = strtolower($e->getMessage());
            $driverCode = (int) ($e->errorInfo[1] ?? 0);
            if ($driverCode === 2006 || $driverCode === 2013 || str_contains($msg, 'gone away') || str_contains($msg, 'lost connection')) {
                $this->log->warning("[DB] Connection lost ({$driverCode}: {$e->getMessage()}) — reconnecting...");
                unset($this->pdo);
                $this->connect();
                return;
            }
            throw $e;
        }
    }

    public function close(): void { unset($this->pdo); }

    public function getPdo(): PDO { return $this->pdo; }

    /**
     * Get Indonesian day name for a given date string.
     * Java robot calculates hCari per patient's tgl_registrasi, not today.
     */
    public function hariForDate(string $date): string
    {
        $dow = (int) date('N', strtotime($date)); // 1=Mon, 7=Sun
        return self::HARI_MAP[$dow] ?? 'SENIN';
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 1: Unsent JKN Bookings (statuskirim = 'Belum')
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Fetch JKN bookings not yet sent to BPJS.
     * Matches Java ANTROL-ROBOT.JAVA lines 73–86.
     */
    public function fetchUnsentJknBookings(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    r.nobooking, r.no_rawat, r.norm as no_rkm_medis, p.nm_pasien,
    r.nohp, r.nomorkartu, r.nik, r.tanggalperiksa,
    COALESCE(mp.nm_poli_bpjs, '') as nm_poli, COALESCE(md.nm_dokter_bpjs, '') as nm_dokter, r.jampraktek,
    r.jeniskunjungan, r.nomorreferensi, r.status, r.validasi,
    r.kodepoli, r.pasienbaru, r.kodedokter,
    r.nomorantrean, r.angkaantrean, r.estimasidilayani,
    r.sisakuotajkn, r.kuotajkn, r.sisakuotanonjkn, r.kuotanonjkn
FROM referensi_mobilejkn_bpjs r
INNER JOIN pasien p ON r.norm = p.no_rkm_medis
LEFT JOIN maping_poli_bpjs mp ON r.kodepoli = mp.kd_poli_bpjs
LEFT JOIN maping_dokter_dpjpvclaim md ON r.kodedokter = md.kd_dokter_bpjs
WHERE r.statuskirim = 'Belum'
  AND r.status != 'Batal'
  AND r.tanggalperiksa BETWEEN :date_from AND :date_to
ORDER BY r.tanggalperiksa
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['date_from' => $dateFrom, 'date_to' => $dateTo]);
        return $stmt->fetchAll();
    }

    public function markBookingAsSent(string $nobooking): bool
    {
        if ($this->dryRun) return true;
        $sql = "UPDATE referensi_mobilejkn_bpjs SET statuskirim = 'Sudah' WHERE nobooking = :nb";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute(['nb' => $nobooking]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 2: Pending Cancellations
    // ═══════════════════════════════════════════════════════════════════════

    public function fetchPendingCancellations(string $dateFrom, string $dateTo): array
    {
        // 1. Fetch from explicit referensi_mobilejkn_bpjs_batal table (Java robot source)
        $sql1 = <<<'SQL'
SELECT 
    b.nobooking, 
    COALESCE(r.no_rawat, '') as no_rawat_batal, 
    b.nomorreferensi, 
    b.keterangan, 
    b.tanggalbatal,
    COALESCE(r.tanggalperiksa, DATE(b.tanggalbatal)) as tanggalperiksa
FROM referensi_mobilejkn_bpjs_batal b
LEFT JOIN referensi_mobilejkn_bpjs r ON r.nobooking = b.nobooking
WHERE b.statuskirim = 'Belum'
  AND date_format(b.tanggalbatal,'%Y-%m-%d') BETWEEN :df AND :dt
SQL;
        $stmt1 = $this->pdo->prepare($sql1);
        $stmt1->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        $rows1 = $stmt1->fetchAll();

        // 2. Fetch from referensi_mobilejkn_bpjs where SIMRS registration is cancelled (stts = 'Batal' or status = 'Batal')
        // OR where patient registration was physically deleted from reg_periksa
        $sql2 = <<<'SQL'
SELECT 
    r.nobooking, 
    COALESCE(r.no_rawat, '') as no_rawat_batal, 
    r.nomorreferensi, 
    CASE 
        WHEN rp.no_rawat IS NULL THEN 'Pendaftaran dihapus di SIMRS'
        ELSE 'Batal periksa di SIMRS'
    END as keterangan, 
    COALESCE(CONCAT(rp.tgl_registrasi, ' ', rp.jam_reg), CONCAT(r.tanggalperiksa, ' 12:00:00')) as tanggalbatal,
    r.tanggalperiksa
FROM referensi_mobilejkn_bpjs r
LEFT JOIN reg_periksa rp ON rp.no_rawat = r.no_rawat AND rp.no_rkm_medis = r.norm
WHERE r.statuskirim = 'Sudah'
  AND r.status != 'Batal'
  AND (
      rp.no_rawat IS NULL
      OR rp.stts = 'Batal'
      OR r.status = 'Batal'
  )
  AND r.tanggalperiksa BETWEEN :df AND :dt
  AND (r.no_rawat = '' OR r.no_rawat NOT IN (SELECT no_rawat FROM referensi_mobilejkn_bpjs_taskid WHERE taskid = '99'))
SQL;
        $stmt2 = $this->pdo->prepare($sql2);
        $stmt2->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        $rows2 = $stmt2->fetchAll();

        // 3. Intra-day duplicate Mobile JKN bookings:
        // Patient booked via Mobile JKN, but arrived and was served under a different walk-in/bridging registration
        // on the same date for the same polyclinic.
        $sql3 = <<<'SQL'
SELECT 
    r.nobooking, 
    COALESCE(r.no_rawat, '') as no_rawat_batal, 
    r.nomorreferensi, 
    CONCAT('Duplikasi antrean Mobile JKN (pasien dilayani via no_rawat ', rp2.no_rawat, ')') as keterangan, 
    CONCAT(rp2.tgl_registrasi, ' ', rp2.jam_reg) as tanggalbatal,
    r.tanggalperiksa
FROM referensi_mobilejkn_bpjs r
INNER JOIN maping_poli_bpjs mp ON mp.kd_poli_bpjs = r.kodepoli
INNER JOIN reg_periksa rp2 ON rp2.no_rkm_medis = r.norm 
    AND rp2.tgl_registrasi = r.tanggalperiksa 
    AND rp2.kd_poli = mp.kd_poli_rs
    AND (r.no_rawat IS NULL OR r.no_rawat = '' OR rp2.no_rawat != r.no_rawat)
WHERE r.statuskirim = 'Sudah'
  AND r.status != 'Batal'
  AND r.tanggalperiksa BETWEEN :df AND :dt
  AND (rp2.stts = 'Sudah' OR EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs_taskid t2 
      WHERE t2.no_rawat = rp2.no_rawat AND t2.taskid IN ('3','4','5','6','7')
  ))
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs_taskid t 
      WHERE t.no_rawat = r.no_rawat AND t.taskid IN ('3','4','5','6','7','99')
  )
SQL;
        $stmt3 = $this->pdo->prepare($sql3);
        $stmt3->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        $rows3 = $stmt3->fetchAll();

        // Merge by nobooking to prevent duplicates
        $merged = [];
        foreach ($rows1 as $r) {
            $merged[$r['nobooking']] = $r;
        }
        foreach ($rows2 as $r) {
            if (!isset($merged[$r['nobooking']])) {
                $merged[$r['nobooking']] = $r;
            }
        }
        foreach ($rows3 as $r) {
            if (!isset($merged[$r['nobooking']])) {
                $merged[$r['nobooking']] = $r;
            }
        }

        return array_values($merged);
    }

    public function markCancellationAsSent(string $nomorreferensi, string $nobooking = ''): bool
    {
        if ($this->dryRun) return true;
        if (!empty($nomorreferensi) && !empty($nobooking)) {
            $sql = "UPDATE referensi_mobilejkn_bpjs_batal SET statuskirim = 'Sudah' WHERE nomorreferensi = :ref OR nobooking = :nb";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['ref' => $nomorreferensi, 'nb' => $nobooking]);
        } elseif (!empty($nomorreferensi)) {
            $sql = "UPDATE referensi_mobilejkn_bpjs_batal SET statuskirim = 'Sudah' WHERE nomorreferensi = :ref";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['ref' => $nomorreferensi]);
        } elseif (!empty($nobooking)) {
            $sql = "UPDATE referensi_mobilejkn_bpjs_batal SET statuskirim = 'Sudah' WHERE nobooking = :nb";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute(['nb' => $nobooking]);
        }
        if (!empty($nobooking)) {
            $sql2 = "UPDATE referensi_mobilejkn_bpjs SET status = 'Batal' WHERE nobooking = :nb";
            $stmt2 = $this->pdo->prepare($sql2);
            $stmt2->execute(['nb' => $nobooking]);
        }
        return true;
    }

    /**
     * Fetch cancelled outpatient registrations in reg_periksa that are NOT yet recorded
     * in referensi_mobilejkn_bpjs as 'Batal' and have no Task 99 record.
     * Used to resolve cancellations for patients whose antrean was created outside SIMRS reference tables.
     */
    public function fetchCancelledRegistrationsWithoutRef(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    rp.no_reg, rp.no_rawat, rp.no_rkm_medis, rp.tgl_registrasi, rp.jam_reg,
    rp.kd_dokter, COALESCE(d.nm_dokter, '') as nm_dokter,
    rp.kd_poli, COALESCE(pol.nm_poli, '') as nm_poli,
    COALESCE(mp.kd_poli_bpjs, '') as kd_poli_bpjs,
    COALESCE(md.kd_dokter_bpjs, '') as kd_dokter_bpjs,
    rp.stts_daftar, rp.stts, rp.kd_pj,
    COALESCE(p.no_ktp, '-') as no_ktp, COALESCE(p.no_peserta, '') as no_peserta, COALESCE(p.no_tlp, '-') as no_tlp
FROM reg_periksa rp
LEFT JOIN dokter d ON rp.kd_dokter = d.kd_dokter
LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
LEFT JOIN maping_poli_bpjs mp ON rp.kd_poli = mp.kd_poli_rs
LEFT JOIN maping_dokter_dpjpvclaim md ON rp.kd_dokter = md.kd_dokter
LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
WHERE rp.tgl_registrasi BETWEEN :df AND :dt
  AND rp.status_lanjut = 'Ralan'
  AND rp.kd_poli != 'IGDK'
  AND rp.stts = 'Batal'
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs_taskid t
      WHERE t.no_rawat = rp.no_rawat AND t.taskid = '99'
  )
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs r
      WHERE r.no_rawat = rp.no_rawat AND r.status = 'Batal'
  )
ORDER BY CONCAT(rp.tgl_registrasi, ' ', rp.jam_reg)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        return $stmt->fetchAll();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 3: JKN Patients with statuskirim='Sudah' — task chain processing
    // Matches Java ANTROL-ROBOT.JAVA lines 227–239 (main JKN query)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Fetch checked-in JKN patients for task chain processing.
     * Matches both no_rawat AND norm (no_rkm_medis) to prevent cross-patient collisions
     * when a no_rawat is recycled after patient deletion/cancellation.
     *
     * LEFT JOIN on dokter/poliklinik ensures patients with missing master records
     * are still fetched (BUG-D: zero patient loss).
     */
    public function fetchJknPatientsForTasks(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    r.nobooking, r.no_rawat, r.norm as no_rkm_medis, r.status, r.validasi, r.tanggalperiksa, r.nomorreferensi,
    rp.no_reg, rp.tgl_registrasi, rp.jam_reg, rp.kd_dokter, rp.kd_poli, rp.stts, rp.kd_pj,
    COALESCE(d.nm_dokter, '') as nm_dokter,
    COALESCE(pol.nm_poli, '') as nm_poli,
    COALESCE(NULLIF(mp.kd_poli_bpjs, ''), r.kodepoli, '') as kd_poli_bpjs,
    COALESCE(NULLIF(md.kd_dokter_bpjs, ''), r.kodedokter, '') as kd_dokter_bpjs
FROM referensi_mobilejkn_bpjs r
INNER JOIN reg_periksa rp ON rp.no_rawat = r.no_rawat AND rp.no_rkm_medis = r.norm
LEFT JOIN dokter d ON rp.kd_dokter = d.kd_dokter
LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
LEFT JOIN maping_poli_bpjs mp ON mp.kd_poli_rs = rp.kd_poli
LEFT JOIN maping_dokter_dpjpvclaim md ON md.kd_dokter = rp.kd_dokter
WHERE r.statuskirim = 'Sudah'
  AND r.status NOT IN ('Batal', 'Gagal')
  AND rp.stts != 'Batal'
  AND r.tanggalperiksa BETWEEN :df AND :dt
ORDER BY r.tanggalperiksa
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        return $stmt->fetchAll();
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Block 4: Missing On-Site Patients (ALL patients not in referensi table)
    // Matches Java ANTROL-ROBOT.JAVA lines 696–701 exactly:
    //   NO kd_pj filter, NO status_lanjut filter, NO IGDK filter
    //   Java fetches ALL, then checks per-patient in loop
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Fetch ALL patients registered but missing from referensi_mobilejkn_bpjs.
     *
     * Uses NOT EXISTS on (no_rawat, norm, status != 'Batal') to ensure new patients
     * reusing a recycled no_rawat after previous patient cancellation are NOT falsely excluded.
     *
     * Excludes cancelled active registrations (rp.stts = 'Batal').
     */
    public function fetchMissingOnsitePatients(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    rp.no_reg, rp.no_rawat, rp.tgl_registrasi, rp.jam_reg,
    rp.kd_dokter, COALESCE(d.nm_dokter, '') as nm_dokter,
    rp.kd_poli, COALESCE(pol.nm_poli, '') as nm_poli,
    rp.stts_daftar, rp.no_rkm_medis, rp.kd_pj, rp.stts,
    COALESCE(p.no_ktp, '-') as no_ktp, COALESCE(p.no_peserta, '') as no_peserta, COALESCE(p.no_tlp, '-') as no_tlp
FROM reg_periksa rp
LEFT JOIN dokter d ON rp.kd_dokter = d.kd_dokter
LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
WHERE rp.tgl_registrasi BETWEEN :df AND :dt
  AND rp.status_lanjut = 'Ralan'
  AND rp.kd_poli != 'IGDK'
  AND rp.stts != 'Batal'
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs rmb
      WHERE rmb.no_rawat = rp.no_rawat
        AND rmb.norm = rp.no_rkm_medis
        AND rmb.status != 'Batal'
  )
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs_batal b
      WHERE b.nobooking = rp.no_rawat OR b.no_rawat_batal = rp.no_rawat
  )
  AND NOT EXISTS (
      SELECT 1 FROM referensi_mobilejkn_bpjs_taskid t
      WHERE t.no_rawat = rp.no_rawat AND t.taskid = '99'
  )
ORDER BY CONCAT(rp.tgl_registrasi, ' ', rp.jam_reg)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Fetch jadwal (schedule) for a doctor+poli+day combination.
     * Matches Java ANTROL-ROBOT.JAVA line 736.
     */
    public function fetchJadwal(string $hari, string $kdDokter, string $kdPoli, string $jamReg = ''): ?array
    {
        $sql = "SELECT * FROM jadwal WHERE hari_kerja=:h AND kd_dokter=:d AND kd_poli=:p ORDER BY jam_mulai ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['h' => $hari, 'd' => $kdDokter, 'p' => $kdPoli]);
        $slots = $stmt->fetchAll();
        if (empty($slots)) return null;

        return self::matchBestJadwalSlot($slots, $jamReg);
    }

    /**
     * Eager-loads ALL task states for a batch of patients.
     * Prevents executing loadTaskState sequentially in a loop.
     *
     * @param string[] $noRawats
     * @return array<string, array> Map of no_rawat => task state array
     */
    public function fetchBatchTaskStates(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        // Initialize default empty states
        $states = [];
        foreach ($noRawats as $nr) {
            $states[$nr] = ['1' => '', '2' => '', '3' => '', '4' => '', '5' => '', '6' => '', '7' => '', '99' => ''];
        }
        
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, taskid, SUBSTRING(waktu, 1, 19) as waktu FROM referensi_mobilejkn_bpjs_taskid WHERE no_rawat IN ($placeholders)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        
        while ($row = $stmt->fetch()) {
            $tid = (string) $row['taskid'];
            $states[$row['no_rawat']][$tid] = 'Sudah';
            $states[$row['no_rawat']]["waktu_{$tid}"] = $row['waktu'];
        }
        return $states;
    }

    /**
     * Legacy single-patient state loader.
     */
    public function loadTaskState(string $noRawat): array
    {
        return $this->fetchBatchTaskStates([$noRawat])[$noRawat];
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Resep / Farmasi
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Eager-loads ALL prescription numbers for a batch of patients.
     * Prevents sequential SELECT queries inside loops.
     *
     * @param string[] $noRawats
     * @return array<string, string> Map of no_rawat => no_resep
     */
    public function fetchBatchNoResep(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, no_resep FROM resep_obat WHERE no_rawat IN ($placeholders)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = $row['no_resep'];
        }
        return $map;
    }

    /**
     * Legacy single-patient prescription lookup.
     */
    public function fetchNoResep(string $noRawat): string
    {
        $map = $this->fetchBatchNoResep([$noRawat]);
        return $map[$noRawat] ?? '';
    }

    /**
     * Fetch SEP reference number for a patient.
     * Java: noskdp first, fallback to no_rujukan.
     */
    public function fetchNomorReferensi(string $noRawat): string
    {
        $sql = "SELECT noskdp, no_rujukan FROM bridging_sep WHERE no_rawat = :nr ORDER BY noskdp DESC LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noRawat]);
        $row = $stmt->fetch();
        if (!$row) return '';
        $noskdp = trim($row['noskdp'] ?? '');
        return $noskdp !== '' ? $noskdp : ($row['no_rujukan'] ?? '');
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Task ID State — per-patient task tracking
    // Matches Java: referensi_mobilejkn_bpjs_taskid table
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Insert task ID. Uses INSERT IGNORE for idempotency (Java: menyimpantf2).
     * @return bool True if new row inserted, false if already existed.
     */
    public function insertTaskId(string $noRawat, string $taskId, string $waktu): bool
    {
        if ($this->dryRun) return true;
        $sql = "INSERT IGNORE INTO referensi_mobilejkn_bpjs_taskid (no_rawat, taskid, waktu) VALUES (:nr, :tid, :w)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noRawat, 'tid' => $taskId, 'w' => $waktu]);
        return $stmt->rowCount() > 0;
    }

    /**
     * Delete task ID on API failure (rollback for retry).
     * Java: Sequel.queryu2("delete from referensi_mobilejkn_bpjs_taskid where taskid='X' and no_rawat='...'")
     */
    public function deleteTaskId(string $noRawat, string $taskId): bool
    {
        if ($this->dryRun) return true;
        $sql = "DELETE FROM referensi_mobilejkn_bpjs_taskid WHERE no_rawat = :nr AND taskid = :tid";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute(['nr' => $noRawat, 'tid' => $taskId]);
    }

    /**
     * Update task ID waktu timestamp in DB (used for repeated tasks like 2nd Task 3).
     */
    public function updateTaskIdWaktu(string $noRawat, string $taskId, string $waktu): bool
    {
        if ($this->dryRun) return true;
        $sql = "UPDATE referensi_mobilejkn_bpjs_taskid SET waktu = :w WHERE no_rawat = :nr AND taskid = :tid";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute(['nr' => $noRawat, 'tid' => $taskId, 'w' => $waktu]);
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Lookup Helpers
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Get the BPJS payer code. Returns 'BPJ' (hardcoded as confirmed from DB).
     */
    public function fetchBpjsPayerCode(): string
    {
        return 'BPJ';
    }

    /**
     * Eager-loads ALL doctor BPJS mappings into an in-memory O(1) hash map.
     * Prevents executing a database SELECT query for every single patient 
     * in the synchronization loop (solving the N+1 problem).
     *
     * @return array<string, string> Associative array of ['kd_dokter' => 'kd_dokter_bpjs']
     */
    public function fetchAllDokterBpjsMappings(): array
    {
        $sql = "SELECT kd_dokter, kd_dokter_bpjs FROM maping_dokter_dpjpvclaim";
        $stmt = $this->pdo->query($sql);
        
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['kd_dokter']] = $row['kd_dokter_bpjs'];
        }
        return $map;
    }

    /**
     * Per-patient BPJS doctor mapping lookup.
     * Matches Java robot: Sequel.cariIsi("select maping_dokter_dpjpvclaim.kd_dokter_bpjs ...")
     */
    public function fetchDokterBpjs(string $kdDokter): string
    {
        $sql = "SELECT kd_dokter_bpjs FROM maping_dokter_dpjpvclaim WHERE kd_dokter = :kd LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['kd' => $kdDokter]);
        $row = $stmt->fetch();
        return $row['kd_dokter_bpjs'] ?? '';
    }

    /**
     * Eager-loads ALL polyclinic BPJS mappings into an in-memory O(1) hash map.
     *
     * @return array<string, string> Associative array of ['kd_poli_rs' => 'kd_poli_bpjs']
     */
    public function fetchAllPoliBpjsMappings(): array
    {
        $sql = "SELECT kd_poli_rs, kd_poli_bpjs FROM maping_poli_bpjs";
        $stmt = $this->pdo->query($sql);
        
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['kd_poli_rs']] = $row['kd_poli_bpjs'];
        }
        return $map;
    }

    /**
     * Per-patient BPJS polyclinic mapping lookup.
     * Matches Java robot: Sequel.cariIsi("select maping_poli_bpjs.kd_poli_bpjs ...")
     */
    public function fetchPoliBpjs(string $kdPoli): string
    {
        $sql = "SELECT kd_poli_bpjs FROM maping_poli_bpjs WHERE kd_poli_rs = :kd LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['kd' => $kdPoli]);
        $row = $stmt->fetch();
        return $row['kd_poli_bpjs'] ?? '';
    }

    /**
     * Fetch patient registration details (tgl_registrasi, jam_reg).
     */
    public function fetchPatientRegInfo(string $noRawat): ?array
    {
        $sql = "SELECT tgl_registrasi, jam_reg FROM reg_periksa WHERE no_rawat = :nr LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noRawat]);
        $row = $stmt->fetch();
        return $row ? $row : null;
    }

    /**
     * Fetch existing nobooking from referensi_mobilejkn_bpjs, or generate a unified MAX+1
     * nobooking (matching index.php lines 523–524) for on-site patients when formatOnsite is enabled.
     * Note: This method only computes/resolves the nobooking string and does NOT insert into referensi_mobilejkn_bpjs.
     */
    public function fetchOrGenerateNobooking(array $p, bool $formatOnsite = true): string
    {
        $noRawat = $p['no_rawat'] ?? '';
        if (empty($noRawat)) return '';
        $norm = $p['no_rkm_medis'] ?? '';

        // 1. Check existing active referensi_mobilejkn_bpjs record matching BOTH no_rawat AND norm (DB takes highest precedence)
        $sql = "SELECT nobooking FROM referensi_mobilejkn_bpjs WHERE no_rawat = :nr" . (!empty($norm) ? " AND norm = :norm" : "") . " AND status != 'Batal' LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $params = ['nr' => $noRawat];
        if (!empty($norm)) {
            $params['norm'] = $norm;
        }
        $stmt->execute($params);
        $row = $stmt->fetch();
        if ($row && !empty($row['nobooking'])) {
            $this->cachedGeneratedBookings[$noRawat] = $row['nobooking'];
            return $row['nobooking'];
        }

        // Check in-memory cache to guarantee identical stable booking code on retries
        if (isset($this->cachedGeneratedBookings[$noRawat])) {
            return $this->cachedGeneratedBookings[$noRawat];
        }

        // 2. If formatting is disabled, fallback to raw no_rawat
        if (!$formatOnsite) {
            return $noRawat;
        }

        // 3. Compute MAX(nobooking)+1 matching index.php (with in-memory monotonic guarantee)
        $tglPeriksa = $p['tgl_registrasi'] ?? date('Y-m-d');
        $sqlMax = "SELECT IFNULL(MAX(CONVERT(RIGHT(nobooking, 6), SIGNED)), 0) + 1 AS maxb FROM referensi_mobilejkn_bpjs WHERE tanggalperiksa = :tgl";
        $stmtMax = $this->pdo->prepare($sqlMax);
        $stmtMax->execute(['tgl' => $tglPeriksa]);
        $maxRow = $stmtMax->fetch();
        $dbMax  = (int) ($maxRow['maxb'] ?? 1);

        $lastSeq = $this->lastGeneratedSeq[$tglPeriksa] ?? 0;
        $maxNum  = max($dbMax, $lastSeq + 1);
        $this->lastGeneratedSeq[$tglPeriksa] = $maxNum;

        $generated = str_replace('-', '', $tglPeriksa) . sprintf('%06d', $maxNum);
        $this->cachedGeneratedBookings[$noRawat] = $generated;
        return $generated;
    }

    /**
     * Purge stale/orphaned task and booking records when a no_rawat is reassigned to a different patient or after cancellation.
     * Returns true if any stale records were purged.
     */
    public function purgeStalePatientRecords(string $noRawat, string $currentNorm): bool
    {
        if (empty($noRawat)) return false;

        $sql = "SELECT norm, status FROM referensi_mobilejkn_bpjs WHERE no_rawat = :nr";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noRawat]);
        $existing = $stmt->fetchAll();

        $needsPurge = false;
        foreach ($existing as $row) {
            if ($row['norm'] !== $currentNorm || $row['status'] === 'Batal') {
                $needsPurge = true;
                break;
            }
        }

        // Also check if taskid table has records while referensi table is empty or mismatched
        if (!$needsPurge) {
            $stmtTaskCheck = $this->pdo->prepare("SELECT 1 FROM referensi_mobilejkn_bpjs_taskid WHERE no_rawat = :nr AND taskid = '99' LIMIT 1");
            $stmtTaskCheck->execute(['nr' => $noRawat]);
            if ($stmtTaskCheck->fetch()) {
                $needsPurge = true;
            }
        }

        if ($needsPurge) {
            if ($this->dryRun) return false;
            unset($this->cachedGeneratedBookings[$noRawat]);
            // Delete mismatched or cancelled referensi record
            $delRef = $this->pdo->prepare("DELETE FROM referensi_mobilejkn_bpjs WHERE no_rawat = :nr AND (norm != :norm OR status = 'Batal')");
            $delRef->execute(['nr' => $noRawat, 'norm' => $currentNorm]);

            // Delete obsolete task IDs from previous patient
            $delTask = $this->pdo->prepare("DELETE FROM referensi_mobilejkn_bpjs_taskid WHERE no_rawat = :nr");
            $delTask->execute(['nr' => $noRawat]);
            return true;
        }

        return false;
    }

    /**
     * Save/synchronize booking record to referensi_mobilejkn_bpjs upon successful /antrean/add response.
     */
    public function saveToReferensiMobileJkn(array $p, string $nobooking, string $nomorRef = ''): bool
    {
        $noRawat = $p['no_rawat'] ?? '';
        if (empty($noRawat) || empty($nobooking)) return false;
        if ($this->dryRun) {
            $this->cachedGeneratedBookings[$noRawat] = $nobooking;
            return true;
        }

        $tglPeriksa = $p['tgl_registrasi'] ?? date('Y-m-d');
        $noReg      = (int) ($p['no_reg'] ?? 1);
        $isJkn      = (($p['kd_pj'] ?? '') === 'BPJ');
        $statusDaftar = match ($p['stts_daftar'] ?? '-') {
            'Baru' => '1',
            default => '0',
        };
        $jamMulai   = substr($p['jam_mulai'] ?? '08:00:00', 0, 5);
        $jamSelesai = substr($p['jam_selesai'] ?? '16:00:00', 0, 5);
        $jamPraktek = "{$jamMulai}-{$jamSelesai}";
        $kdPoliBpjs = $p['kd_poli_bpjs'] ?? '';
        $kdDokterBpjs = $p['kd_dokter_bpjs'] ?? '';
        $kuota      = (int) ($p['kuota'] ?? 30);
        $estimasiMs = strtotime("{$tglPeriksa} {$jamMulai}") * 1000;

        $insertSql = "INSERT INTO referensi_mobilejkn_bpjs 
            (nobooking, no_rawat, nomorkartu, nik, nohp, kodepoli, pasienbaru, norm, tanggalperiksa, kodedokter, jampraktek, jeniskunjungan, nomorreferensi, nomorantrean, angkaantrean, estimasidilayani, sisakuotajkn, kuotajkn, sisakuotanonjkn, kuotanonjkn, status, validasi, statuskirim)
            VALUES (:nb, :nr, :nk, :nik, :hp, :kp, :pb, :rm, :tgl, :kd, :jp, '3 (Kontrol)', :ref, :na, :aa, :est, :skj, :kj, :sknj, :knj, 'Checkin', NOW(), 'Sudah')
            ON DUPLICATE KEY UPDATE statuskirim = 'Sudah', status = IF(status = 'Gagal', 'Checkin', status)";

        $stmtIns = $this->pdo->prepare($insertSql);
        $cleanHp = substr(preg_replace('/[^0-9]/', '', (string)($p['no_tlp'] ?? '')) ?: '080000000000', 0, 15);
        $cleanNik = substr(trim((string)($p['no_ktp'] ?? '')), 0, 30) ?: '-';
        $cleanKartu = substr(trim((string)($p['no_peserta'] ?? '')), 0, 25) ?: '-';
        $cleanRef = substr(trim((string)$nomorRef), 0, 40);

        $this->cachedGeneratedBookings[$noRawat] = $nobooking;
        return $stmtIns->execute([
            'nb' => $nobooking,
            'nr' => $noRawat,
            'nk' => $isJkn ? $cleanKartu : '-',
            'nik' => $isJkn ? $cleanNik : '-',
            'hp' => $cleanHp,
            'kp' => substr((string)$kdPoliBpjs, 0, 15),
            'pb' => $statusDaftar,
            'rm' => substr((string)($p['no_rkm_medis'] ?? ''), 0, 15),
            'tgl' => $tglPeriksa,
            'kd' => substr((string)$kdDokterBpjs, 0, 20),
            'jp' => $jamPraktek,
            'ref' => $cleanRef,
            'na' => substr("{$kdPoliBpjs}-{$noReg}", 0, 15),
            'aa' => $noReg,
            'est' => $estimasiMs,
            'skj' => max(0, $kuota - $noReg),
            'kj' => $kuota,
            'sknj' => max(0, $kuota - $noReg),
            'knj' => $kuota,
        ]);
    }

    /**
     * Mark a booking as failed/un-retryable in referensi_mobilejkn_bpjs (e.g. SEP issued externally).
     * Prevents infinite loop re-queries in daemon mode.
     */
    public function markBookingAsFailed(array $p, string $nobooking, string $nomorRef = ''): bool
    {
        $noRawat = $p['no_rawat'] ?? '';
        if (empty($noRawat) || empty($nobooking)) return false;
        if ($this->dryRun) return true;

        $tglPeriksa = $p['tgl_registrasi'] ?? date('Y-m-d');
        $noReg      = (int) ($p['no_reg'] ?? 1);
        $isJkn      = (($p['kd_pj'] ?? '') === 'BPJ');
        $statusDaftar = match ($p['stts_daftar'] ?? '-') {
            'Baru' => '1',
            default => '0',
        };
        $jamMulai   = substr($p['jam_mulai'] ?? '08:00:00', 0, 5);
        $jamSelesai = substr($p['jam_selesai'] ?? '16:00:00', 0, 5);
        $jamPraktek = "{$jamMulai}-{$jamSelesai}";
        $kdPoliBpjs = $p['kd_poli_bpjs'] ?? '';
        $kdDokterBpjs = $p['kd_dokter_bpjs'] ?? '';
        $kuota      = (int) ($p['kuota'] ?? 30);
        $estimasiMs = strtotime("{$tglPeriksa} {$jamMulai}") * 1000;

        $insertSql = "INSERT INTO referensi_mobilejkn_bpjs
            (nobooking, no_rawat, nomorkartu, nik, nohp, kodepoli, pasienbaru, norm, tanggalperiksa, kodedokter, jampraktek, jeniskunjungan, nomorreferensi, nomorantrean, angkaantrean, estimasidilayani, sisakuotajkn, kuotajkn, sisakuotanonjkn, kuotanonjkn, status, validasi, statuskirim)
            VALUES (:nb, :nr, :nk, :nik, :hp, :kp, :pb, :rm, :tgl, :kd, :jp, '3 (Kontrol)', :ref, :na, :aa, :est, :skj, :kj, :sknj, :knj, 'Gagal', NOW(), 'Sudah')
            ON DUPLICATE KEY UPDATE status = 'Gagal', statuskirim = 'Sudah'";

        $stmtIns = $this->pdo->prepare($insertSql);
        $cleanHp = substr(preg_replace('/[^0-9]/', '', (string)($p['no_tlp'] ?? '')) ?: '080000000000', 0, 15);
        $cleanNik = substr(trim((string)($p['no_ktp'] ?? '')), 0, 30) ?: '-';
        $cleanKartu = substr(trim((string)($p['no_peserta'] ?? '')), 0, 25) ?: '-';
        $cleanRef = substr(trim((string)$nomorRef), 0, 40);

        $this->cachedGeneratedBookings[$noRawat] = $nobooking;
        return $stmtIns->execute([
            'nb' => $nobooking,
            'nr' => $noRawat,
            'nk' => $isJkn ? $cleanKartu : '-',
            'nik' => $isJkn ? $cleanNik : '-',
            'hp' => $cleanHp,
            'kp' => substr((string)$kdPoliBpjs, 0, 15),
            'pb' => $statusDaftar,
            'rm' => substr((string)($p['no_rkm_medis'] ?? ''), 0, 15),
            'tgl' => $tglPeriksa,
            'kd' => substr((string)$kdDokterBpjs, 0, 20),
            'jp' => $jamPraktek,
            'ref' => $cleanRef,
            'na' => substr("{$kdPoliBpjs}-{$noReg}", 0, 15),
            'aa' => $noReg,
            'est' => $estimasiMs,
            'skj' => max(0, $kuota - $noReg),
            'kj' => $kuota,
            'sknj' => max(0, $kuota - $noReg),
            'knj' => $kuota,
        ]);
    }

    /**
     * Delete unconfirmed or failed booking record from referensi_mobilejkn_bpjs.
     */
    public function deleteReferensiMobileJkn(string $noRawat, string $nobooking = ''): bool
    {
        if (empty($noRawat) && empty($nobooking)) return false;
        if ($this->dryRun) return true;

        $sql = "DELETE FROM referensi_mobilejkn_bpjs WHERE (no_rawat = :nr OR nobooking = :nb) AND statuskirim != 'Sudah'";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute([
            'nr' => $noRawat,
            'nb' => $nobooking ?: $noRawat,
        ]);
    }





    /**
     * Check if a prescription is racikan (compounded).
     * Java: Sequel.cariInteger("select count(*) from resep_dokter_racikan where no_resep=?") > 0
     */
    public function isRacikan(string $noResep): bool
    {
        $sql = "SELECT COUNT(*) AS cnt FROM resep_dokter_racikan WHERE no_resep = :nr";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noResep]);
        $row = $stmt->fetch();
        return ((int)($row['cnt'] ?? 0)) > 0;
    }

    /**
     * Get resep type string for API payload.
     */
    public function fetchResepType(string $noResep): string
    {
        return $this->isRacikan($noResep) ? 'Racikan' : 'Non Racikan';
    }

    /**
     * Check if patient is cancelled.
     * Java log line 108: "select now() from reg_periksa where stts='Batal' and no_rawat=?"
     */
    public function isCancelled(string $noRawat): bool
    {
        $sql = "SELECT 1 FROM reg_periksa WHERE stts = 'Batal' AND no_rawat = :nr LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nr' => $noRawat]);
        return $stmt->fetch() !== false;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Batch Eager-Loading (Fix #5, #7 — eliminate N+1 queries)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Eager-load racikan status for a batch of prescriptions.
     * Prevents per-patient SELECT inside the task chain loop.
     *
     * @param string[] $noReseps
     * @return array<string, bool> Set of no_resep => true for racikan prescriptions
     */
    public function fetchBatchIsRacikan(array $noReseps): array
    {
        if (empty($noReseps)) return [];
        $placeholders = implode(',', array_fill(0, count($noReseps), '?'));
        $sql = "SELECT no_resep FROM resep_dokter_racikan WHERE no_resep IN ($placeholders) GROUP BY no_resep";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noReseps));
        $set = [];
        while ($row = $stmt->fetch()) {
            $set[$row['no_resep']] = true;
        }
        return $set;
    }

    /**
     * Eager-load ALL jadwal into an in-memory hash map keyed by "hari|dokter|poli".
     * Supports multiple working shifts/slots per doctor per day.
     *
     * @return array<string, array[]> Map of "hari_kerja|kd_dokter|kd_poli" => list of jadwal slots
     */
    public function fetchAllJadwal(): array
    {
        $sql = "SELECT hari_kerja, kd_dokter, kd_poli, jam_mulai, jam_selesai, kuota FROM jadwal ORDER BY jam_mulai ASC";
        $stmt = $this->pdo->query($sql);
        $map = [];
        while ($row = $stmt->fetch()) {
            $key = "{$row['hari_kerja']}|{$row['kd_dokter']}|{$row['kd_poli']}";
            if (!isset($map[$key])) {
                $map[$key] = [];
            }
            $map[$key][] = $row;
        }
        return $map;
    }

    /**
     * Build synthetic schedule for doctor who practiced without a pre-registered schedule in SIMRS.
     */
    public static function buildSyntheticJadwal(string $hari, string $jamReg): array
    {
        $jamMulai = !empty($jamReg) ? substr($jamReg, 0, 5) . ':00' : '08:00:00';
        $calculatedEnd = strtotime($jamMulai) + 7200;
        $jamSelesai = (date('Y-m-d', $calculatedEnd) === date('Y-m-d', strtotime($jamMulai)))
            ? date('H:i:s', $calculatedEnd)
            : '23:59:00';
        return [
            'hari_kerja'  => $hari,
            'jam_mulai'   => $jamMulai,
            'jam_selesai' => $jamSelesai,
            'kuota'       => 30,
        ];
    }

    /**
     * Lookup best matching jadwal slot from pre-loaded hash map, with synthetic fallback.
     * Prevents dropping patients whose schedule was not entered in SIMRS jadwal table.
     */
    public static function fetchJadwalWithFallback(array $jadwalDict, string $hari, string $kdDokter, string $kdPoli, string $jamReg = ''): array
    {
        $jadwal = self::lookupJadwal($jadwalDict, $hari, $kdDokter, $kdPoli, $jamReg);
        if ($jadwal !== null) {
            return $jadwal;
        }
        return self::buildSyntheticJadwal($hari, $jamReg);
    }

    /**
     * Lookup best matching jadwal slot from pre-loaded hash map.
     */
    public static function lookupJadwal(array $jadwalDict, string $hari, string $kdDokter, string $kdPoli, string $jamReg = ''): ?array
    {
        $key = "{$hari}|{$kdDokter}|{$kdPoli}";
        $slots = $jadwalDict[$key] ?? [];
        if (empty($slots)) {
            return null;
        }
        return self::matchBestJadwalSlot($slots, $jamReg);
    }

    /**
     * Match the best schedule slot for a given patient registration/appointment time (jamReg).
     */
    public static function matchBestJadwalSlot(array $slots, string $jamReg): array
    {
        if (count($slots) === 1 || empty($jamReg)) {
            return $slots[0];
        }

        $targetTime = strlen($jamReg) === 5 ? $jamReg . ':00' : $jamReg;

        // 1. Exact match: targetTime falls between jam_mulai and jam_selesai
        foreach ($slots as $slot) {
            if ($targetTime >= $slot['jam_mulai'] && $targetTime <= $slot['jam_selesai']) {
                return $slot;
            }
        }

        // 2. Proximity match: find slot with minimum time distance from targetTime
        $bestSlot = $slots[0];
        $targetTs = strtotime("1970-01-01 $targetTime");
        $minDiff  = abs($targetTs - strtotime("1970-01-01 " . $slots[0]['jam_mulai']));

        foreach ($slots as $slot) {
            $diffStart = abs($targetTs - strtotime("1970-01-01 " . $slot['jam_mulai']));
            if ($diffStart < $minDiff) {
                $minDiff  = $diffStart;
                $bestSlot = $slot;
            }
        }

        return $bestSlot;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Fix #1: Real Task 3 timestamps from mutasi_berkas (ANTROL-ROBOT.JAVA)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Eager-load real Task 3 timestamps from mutasi_berkas.dikirim.
     * ANTROL-ROBOT.JAVA uses real delivery timestamps when available,
     * only falling back to inference when missing.
     *
     * @param string[] $noRawats
     * @return array<string, string> Map of no_rawat => dikirim datetime (Y-m-d H:i:s)
     */
    public function fetchBatchMutasiBerkas(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, dikirim FROM mutasi_berkas
                WHERE no_rawat IN ($placeholders)
                  AND dikirim IS NOT NULL
                  AND dikirim != ''
                  AND dikirim NOT LIKE '0000%'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = substr($row['dikirim'], 0, 19);
        }
        return $map;
    }

    /**
     * Fetch active registrations mistakenly marked 'Gagal' in referensi_mobilejkn_bpjs
     * so the processor can reconcile them if an active booking already exists on BPJS.
     */
    public function fetchFailedBookingsForReconcile(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    r.nobooking, r.no_rawat, r.norm as no_rkm_medis, r.tanggalperiksa, r.nomorreferensi,
    rp.no_reg, rp.tgl_registrasi, rp.jam_reg, rp.kd_dokter, rp.kd_poli, rp.kd_pj, rp.stts,
    COALESCE(p.no_ktp, '-') as no_ktp, COALESCE(p.no_peserta, '') as no_peserta,
    COALESCE(mp.kd_poli_bpjs, '') as kd_poli_bpjs,
    COALESCE(md.kd_dokter_bpjs, '') as kd_dokter_bpjs
FROM referensi_mobilejkn_bpjs r
INNER JOIN reg_periksa rp ON rp.no_rawat = r.no_rawat AND rp.no_rkm_medis = r.norm
LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
LEFT JOIN maping_poli_bpjs mp ON mp.kd_poli_rs = rp.kd_poli
LEFT JOIN maping_dokter_dpjpvclaim md ON md.kd_dokter = rp.kd_dokter
WHERE r.status = 'Gagal'
  AND rp.status_lanjut = 'Ralan'
  AND rp.stts != 'Batal'
  AND r.tanggalperiksa BETWEEN :df AND :dt
ORDER BY r.tanggalperiksa
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['df' => $dateFrom, 'dt' => $dateTo]);
        return $stmt->fetchAll();
    }

    /**
     * Check whether a BPJS kodebooking is already bound in referensi_mobilejkn_bpjs
     * to a DIFFERENT active SIMRS visit (prevents cross-visit cancellation collisions).
     */
    public function isBookingOwnedByActiveVisit(string $kodebooking, string $excludingNoRawat): bool
    {
        if (empty($kodebooking)) {
            return false;
        }
        $sql = "SELECT 1
                FROM referensi_mobilejkn_bpjs r
                INNER JOIN reg_periksa rp ON rp.no_rawat = r.no_rawat AND rp.no_rkm_medis = r.norm
                WHERE r.nobooking = :nb
                  AND r.no_rawat != :nr
                  AND r.status != 'Batal'
                  AND rp.stts != 'Batal'
                LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(['nb' => $kodebooking, 'nr' => $excludingNoRawat]);
        return (bool) $stmt->fetchColumn();
    }

    /**
     * Recover a booking's status when confirmed active on BPJS (e.g. clearing false 'Gagal').
     */
    public function recoverBookingStatus(string $nobooking, string $status = 'Checkin'): bool
    {
        if (empty($nobooking)) return false;
        if ($this->dryRun) return true;
        $sql = "UPDATE referensi_mobilejkn_bpjs SET status = :st, statuskirim = 'Sudah' WHERE nobooking = :nb AND status = 'Gagal'";
        $stmt = $this->pdo->prepare($sql);
        return $stmt->execute(['st' => $status, 'nb' => $nobooking]);
    }

    /**
     * Reconcile a falsely marked 'Gagal' row (possibly stored under a generated numeric nobooking)
     * with the canonical kodebooking active on BPJS (e.g. slash-formatted no_rawat from SIMRS GUI).
     */
    public function reconcileFailedBooking(string $oldNobooking, string $newNobooking, string $status = 'Checkin'): bool
    {
        if (empty($oldNobooking) || empty($newNobooking)) return false;
        if ($this->dryRun) return true;

        if ($oldNobooking === $newNobooking) {
            return $this->recoverBookingStatus($newNobooking, $status);
        }

        $chk = $this->pdo->prepare("SELECT COUNT(*) FROM referensi_mobilejkn_bpjs WHERE nobooking = :nb");
        $chk->execute(['nb' => $newNobooking]);
        if ((int) $chk->fetchColumn() > 0) {
            $del = $this->pdo->prepare("DELETE FROM referensi_mobilejkn_bpjs WHERE nobooking = :old AND status = 'Gagal'");
            $del->execute(['old' => $oldNobooking]);

            $upd = $this->pdo->prepare(
                "UPDATE referensi_mobilejkn_bpjs
                 SET status = IF(status IN ('Gagal', 'Belum'), :st, status), statuskirim = 'Sudah'
                 WHERE nobooking = :nb"
            );
            return $upd->execute(['st' => $status, 'nb' => $newNobooking]);
        }

        $upd = $this->pdo->prepare(
            "UPDATE referensi_mobilejkn_bpjs
             SET nobooking = :nb, status = :st, statuskirim = 'Sudah'
             WHERE nobooking = :old AND status = 'Gagal'"
        );
        return $upd->execute(['nb' => $newNobooking, 'st' => $status, 'old' => $oldNobooking]);
    }

    /**
     * Eager-load SEP records from bridging_sep for a batch of no_rawat.
     *
     * @param string[] $noRawats
     * @return array<string, array{no_sep: string, tglsep: string, noskdp: string, no_rujukan: string}>
     */
    public function fetchBatchSep(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, no_sep, tglsep, COALESCE(noskdp, '') as noskdp, COALESCE(no_rujukan, '') as no_rujukan
                FROM bridging_sep
                WHERE no_rawat IN ($placeholders)";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = [
                'no_sep'     => (string) $row['no_sep'],
                'tglsep'     => (string) $row['tglsep'],
                'noskdp'     => (string) $row['noskdp'],
                'no_rujukan' => (string) $row['no_rujukan'],
            ];
        }
        return $map;
    }

    /**
     * Eager-load earliest and latest pemeriksaan_ralan timestamps per no_rawat.
     *
     * @param string[] $noRawats
     * @return array<string, array{first: string, last: string}>
     */
    public function fetchBatchPemeriksaanRalanRange(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat,
                       MIN(CONCAT(tgl_perawatan, ' ', jam_rawat)) as first_waktu,
                       MAX(CONCAT(tgl_perawatan, ' ', jam_rawat)) as last_waktu
                FROM pemeriksaan_ralan
                WHERE no_rawat IN ($placeholders)
                  AND tgl_perawatan IS NOT NULL
                  AND tgl_perawatan != '0000-00-00'
                GROUP BY no_rawat";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = [
                'first' => substr((string) $row['first_waktu'], 0, 19),
                'last'  => substr((string) $row['last_waktu'], 0, 19),
            ];
        }
        return $map;
    }

    /**
     * Eager-load real Task 4 timestamps from pemeriksaan_ralan (tgl_perawatan + jam_rawat).
     * Matches frmUtama.java line 703.
     */
    public function fetchBatchPemeriksaanRalan(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, CONCAT(tgl_perawatan, ' ', jam_rawat) as waktu FROM pemeriksaan_ralan
                WHERE no_rawat IN ($placeholders)
                  AND tgl_perawatan IS NOT NULL
                  AND tgl_perawatan != '0000-00-00'
                ORDER BY tgl_perawatan ASC, jam_rawat ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            if (!isset($map[$row['no_rawat']])) {
                $map[$row['no_rawat']] = substr($row['waktu'], 0, 19);
            }
        }
        return $map;
    }

    /**
     * Eager-load real Task 4 fallback timestamps from mutasi_berkas.diterima.
     * Matches frmUtama.java line 705.
     */
    public function fetchBatchMutasiDiterima(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, diterima FROM mutasi_berkas
                WHERE no_rawat IN ($placeholders)
                  AND diterima IS NOT NULL
                  AND diterima != ''
                  AND diterima NOT LIKE '0000%'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = substr($row['diterima'], 0, 19);
        }
        return $map;
    }

    /**
     * Eager-load real Task 5 timestamps from mutasi_berkas.kembali.
     * Matches frmUtama.java line 735.
     */
    public function fetchBatchMutasiKembali(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, kembali FROM mutasi_berkas
                WHERE no_rawat IN ($placeholders)
                  AND kembali IS NOT NULL
                  AND kembali != ''
                  AND kembali NOT LIKE '0000%'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = substr($row['kembali'], 0, 19);
        }
        return $map;
    }

    /**
     * Eager-load real Task 6 timestamps from resep_obat (preferring tgl_peresepan + jam_peresepan, falling back to tgl_perawatan + jam).
     * Matches frmUtama.java line 788.
     */
    public function fetchBatchResepObatRalan(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat,
                       MIN(
                           CASE
                               WHEN tgl_peresepan IS NOT NULL AND tgl_peresepan != '0000-00-00'
                                   THEN CONCAT(tgl_peresepan, ' ', jam_peresepan)
                               WHEN tgl_perawatan IS NOT NULL AND tgl_perawatan != '0000-00-00'
                                   THEN CONCAT(tgl_perawatan, ' ', jam)
                               ELSE NULL
                           END
                       ) as waktu
                FROM resep_obat
                WHERE no_rawat IN ($placeholders)
                  AND status = 'ralan'
                GROUP BY no_rawat";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            if (!empty($row['waktu'])) {
                $map[$row['no_rawat']] = substr((string) $row['waktu'], 0, 19);
            }
        }
        return $map;
    }

    /**
     * Eager-load real Task 7 timestamps from resep_obat (tgl_penyerahan + jam_penyerahan).
     * Matches frmUtama.java line 817.
     */
    public function fetchBatchResepObatPenyerahan(array $noRawats): array
    {
        if (empty($noRawats)) return [];
        $placeholders = implode(',', array_fill(0, count($noRawats), '?'));
        $sql = "SELECT no_rawat, CONCAT(tgl_penyerahan, ' ', jam_penyerahan) as waktu FROM resep_obat
                WHERE no_rawat IN ($placeholders)
                  AND status = 'ralan'
                  AND tgl_penyerahan IS NOT NULL
                  AND tgl_penyerahan != '0000-00-00'
                  AND jam_penyerahan != '00:00:00'";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute(array_values($noRawats));
        $map = [];
        while ($row = $stmt->fetch()) {
            $map[$row['no_rawat']] = substr($row['waktu'], 0, 19);
        }
        return $map;
    }

    // ═══════════════════════════════════════════════════════════════════════
    // Fix #4: Block 5 — Unsent SEP Recovery (from ANTROL-ROBOT.JAVA)
    // ═══════════════════════════════════════════════════════════════════════

    /**
     * Fetch BPJS patients who have a SEP but zero taskid records.
     * This is the safety net for patients completely missed by Blocks 1-4.
     *
     * Matches ANTROL-ROBOT.JAVA lines 1233-1238 exactly:
     *  - NOT IN taskid is INSIDE the bridging_sep subquery (no date filter)
     *  - stts='Sudah' filter ensures only completed visits are processed (BUG-B)
     *  - LEFT JOIN ensures patients with missing master records are fetched (BUG-D)
     */
    public function fetchUnsentSepPatients(string $dateFrom, string $dateTo): array
    {
        $sql = <<<'SQL'
SELECT
    rp.no_reg, rp.no_rawat, rp.tgl_registrasi, rp.jam_reg,
    rp.kd_dokter, COALESCE(d.nm_dokter, '') as nm_dokter,
    rp.kd_poli, COALESCE(pol.nm_poli, '') as nm_poli,
    rp.stts_daftar, rp.no_rkm_medis, rp.kd_pj, rp.stts,
    COALESCE(p.no_ktp, '-') as no_ktp, COALESCE(p.no_peserta, '') as no_peserta, COALESCE(p.no_tlp, '-') as no_tlp
FROM reg_periksa rp
LEFT JOIN dokter d ON rp.kd_dokter = d.kd_dokter
LEFT JOIN poliklinik pol ON rp.kd_poli = pol.kd_poli
LEFT JOIN pasien p ON rp.no_rkm_medis = p.no_rkm_medis
WHERE rp.tgl_registrasi BETWEEN :df AND :dt
  AND rp.kd_pj = 'BPJ'
  AND rp.stts = 'Sudah'
  AND rp.status_lanjut = 'Ralan'
  AND rp.kd_poli != 'IGDK'
  AND rp.no_rawat IN (
      SELECT c.no_rawat FROM bridging_sep c
      WHERE c.tglsep BETWEEN :df2 AND :dt2
        AND c.no_rawat NOT IN (
            SELECT no_rawat FROM referensi_mobilejkn_bpjs_taskid
        )
        AND NOT EXISTS (
            SELECT 1 FROM referensi_mobilejkn_bpjs r
            WHERE r.no_rawat = c.no_rawat
              AND (r.status = 'Gagal' OR (r.statuskirim = 'Sudah' AND r.status != 'Batal'))
        )
  )
ORDER BY CONCAT(rp.tgl_registrasi, ' ', rp.jam_reg)
SQL;
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([
            'df'  => $dateFrom, 'dt'  => $dateTo,
            'df2' => $dateFrom, 'dt2' => $dateTo,
        ]);
        return $stmt->fetchAll();
    }

    /**
     * Fetch the full JKN booking record by no_rawat to support dynamic on-demand booking addition.
     */
    public function fetchBookingByNoRawat(string $noRawat, string $norm = ''): ?array
    {
        $sql = <<<'SQL'
SELECT
    r.nobooking, r.no_rawat, r.norm as no_rkm_medis, p.nm_pasien,
    r.nohp, r.nomorkartu, r.nik, r.tanggalperiksa,
    COALESCE(mp.nm_poli_bpjs, '') as nm_poli, COALESCE(md.nm_dokter_bpjs, '') as nm_dokter, r.jampraktek,
    r.jeniskunjungan, r.nomorreferensi, r.status, r.validasi,
    r.kodepoli, r.pasienbaru, r.kodedokter,
    r.nomorantrean, r.angkaantrean, r.estimasidilayani,
    r.sisakuotajkn, r.kuotajkn, r.sisakuotanonjkn, r.kuotanonjkn
FROM referensi_mobilejkn_bpjs r
INNER JOIN pasien p ON r.norm = p.no_rkm_medis
LEFT JOIN maping_poli_bpjs mp ON r.kodepoli = mp.kd_poli_bpjs
LEFT JOIN maping_dokter_dpjpvclaim md ON r.kodedokter = md.kd_dokter_bpjs
WHERE r.no_rawat = :nr
  AND r.status != 'Batal'
SQL;
        $params = ['nr' => $noRawat];
        if (!empty($norm)) {
            $sql .= " AND r.norm = :norm";
            $params['norm'] = $norm;
        }
        $sql .= " LIMIT 1";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $row = $stmt->fetch();
        return $row ?: null;
    }
}

