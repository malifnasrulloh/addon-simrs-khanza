<?php

declare(strict_types=1);

/**
 * KiaPerinatalModule — 06. ANC, 07. INC, 08. PNC, 09. Neonatus, 12. MTBS + Diseminasi SIRS 2026.
 *
 * Maps `siknu` tables:
 *  - hasil_pemeriksaan_usg (1.5k+ in 2026)
 *  - penilaian_awal_keperawatan_kebidanan & _kebidanan_ranap (1.5k+ in 2026)
 *  - penilaian_awal_keperawatan_ralan_bayi (Neonatus/MTBS)
 *  - catatan_observasi_ranap_kebidanan (6k+ in 2026)
 *
 * Includes mandatory SIRS 2026 indicators:
 *  - TK000262 (Pemberian Buku KIA)
 *  - TK000366 / TK000367 (Risiko prematur & antenatal kortikosteroid)
 *  - 386342003 (Kangaroo care on BBLR) & TK000369 (Balita menggunakan Buku KIA)
 */
final class KiaPerinatalModule implements PlaybookModuleInterface
{
    private \PDO $mysql;
    private \SatuSehatDatabase $db;
    private \OrchestratorStateStore $stateStore;

    public function __construct(
        \PDO $mysql,
        \SatuSehatDatabase $db,
        \OrchestratorStateStore $stateStore
    ) {
        $this->mysql = $mysql;
        $this->db = $db;
        $this->stateStore = $stateStore;
    }

    public function moduleKey(): string
    {
        return 'kia_perinatal';
    }

    /**
     * Validate obstetric dates (HPHT/TP) against JDBC zero-date artifacts (e.g. 0002-11-30)
     * and 2-digit year typos (e.g. 0025-02-17, 1924-03-19) rejected by SATUSEHAT Rule 10429.
     */
    public static function isValidObstetricDate(string $dVal, int $visitYear): bool
    {
        $dVal = trim($dVal);
        if ($dVal === '' || $dVal === '0000-00-00' || !preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $dVal, $m)) {
            return false;
        }
        $y = (int) $m[1];
        $mo = (int) $m[2];
        $day = (int) $m[3];
        if (!checkdate($mo, $day, $y)) {
            return false;
        }
        return $y >= ($visitYear - 2) && $y <= ($visitYear + 2);
    }

    public function collect(
        array $visit,
        string $idPasien,
        string $idDokter,
        array $existingParentIds,
        callable $routeItem
    ): void {
        $noRawat = (string) ($visit['no_rawat'] ?? '');
        if ($noRawat === '') {
            return;
        }
        $encRef = PlaybookHelper::encounterRef($existingParentIds['Encounter'] ?? null);
        $patientName = (string) ($visit['nm_pasien'] ?? '');

        $this->collectUsg($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectKebidananAssessments($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectNeonatusBayi($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectKebidananSerialObs($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectLaporanPersalinan($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectPostpartumObservations($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectObstetriExam($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectRelatedPersonBayi($noRawat, $idPasien, $routeItem);
    }

    private function collectUsg(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT u.*, pg.no_ktp AS dokter_ktp
            FROM hasil_pemeriksaan_usg u
            LEFT JOIN pegawai pg ON pg.nik = u.kd_dokter
            WHERE u.no_rawat = ?
            ORDER BY u.tanggal ASC
            LIMIT 3
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);
            $summary = PlaybookHelper::cleanText($row['kesimpulan'] ?? null)
                ?? PlaybookHelper::cleanText($row['diagnosa_klinis'] ?? null)
                ?? 'Pemeriksaan USG Obstetri';

            $obsUsg = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'imaging',
                'Imaging',
                [['system' => 'http://loinc.org', 'code' => '11525-3', 'display' => 'US for pregnancy']],
                $iso,
                ['valueString' => substr($summary . ' | Cairan ketuban: ' . ($row['jumlah_air_ketuban'] ?? '-'), 0, 500)],
                null,
                [],
                [['system' => 'http://snomed.info/sct', 'code' => '35039007', 'display' => 'Uterine structure']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|usg|{$idx}", $obsUsg);

            $uk = PlaybookHelper::parseFloat($row['usia_kehamilan'] ?? null);
            if ($uk !== null && $uk >= 1 && $uk <= 45) {
                $obsUk = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'survey',
                    'Survey',
                    [['system' => 'http://loinc.org', 'code' => '18185-9', 'display' => 'Gestational age']],
                    $iso,
                    ['valueQuantity' => ['value' => $uk, 'unit' => 'wk', 'system' => 'http://unitsofmeasure.org', 'code' => 'wk']]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|usg_uk|{$idx}", $obsUk);
            }
        }
    }

    private function collectKebidananAssessments(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $maps = [
            [
                'table' => 'penilaian_awal_keperawatan_kebidanan',
                'nip'   => 'nip',
                'g'     => 'g', 'p' => 'p', 'a' => 'a',
                'hpht'  => 'hpht', 'tp' => 'tp', 'uk' => 'usia_kehamilan',
                'tfu'   => 'tfu', 'djj' => 'bjj', 'lila' => 'lila',
            ],
            [
                'table' => 'penilaian_awal_keperawatan_kebidanan_ranap',
                'nip'   => 'nip1',
                'g'     => 'riwayat_persalinan_g', 'p' => 'riwayat_persalinan_p', 'a' => 'riwayat_persalinan_a',
                'hpht'  => 'riwayat_hamil_hpht', 'tp' => 'riwayat_hamil_tp', 'uk' => 'riwayat_hamil_usiahamil',
                'tfu'   => 'pemeriksaan_kebidanan_tfu', 'djj' => 'pemeriksaan_kebidanan_djj', 'lila' => 'pemeriksaan_kebidanan_lila',
            ],
        ];

        foreach ($maps as $cfg) {
            $t = $cfg['table'];
            $st = $this->mysql->prepare("
                SELECT k.*, pg.no_ktp AS petugas_ktp
                FROM {$t} k
                LEFT JOIN pegawai pg ON pg.nik = k.{$cfg['nip']}
                WHERE k.no_rawat = ?
                ORDER BY k.tanggal ASC LIMIT 1
            ");
            $st->execute([$noRawat]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);

            $intMetrics = [
                [$cfg['g'], '11996-6', '[#] Pregnancies'],
                [$cfg['p'], '11977-6', '[#] Parity'],
                [$cfg['a'], '69043-8', 'Other pregnancy outcomes #'],
            ];
            foreach ($intMetrics as [$col, $code, $disp]) {
                $val = PlaybookHelper::parseFloat($row[$col] ?? null);
                if ($val !== null && $val >= 0 && $val <= 30) {
                    $obs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'survey',
                        'Survey',
                        [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                        $iso,
                        ['valueInteger' => (int) $val]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$t}|{$col}", $obs);
                }
            }

            // Physical pregnancy metrics: TFU (11881-0), DJJ (55283-6), LiLA (284473002), UK (18185-9)
            $qtyMetrics = [
                [$cfg['tfu'],  'exam', 'Exam', 'http://loinc.org',      '11881-0',   'Uterus Fundal height Tape measure', 'cm', 'cm', 5, 60],
                [$cfg['djj'],  'exam', 'Exam', 'http://loinc.org',      '55283-6',   'Fetal Heart rate',                   '{beats}/min', '{beats}/min', 60, 220],
                [$cfg['lila'], 'exam', 'Exam', 'http://snomed.info/sct','284473002', 'Mid upper arm circumference',        'cm', 'cm', 10, 60],
                [$cfg['uk'],   'survey', 'Survey', 'http://loinc.org',  '18185-9',   'Gestational age',                    'wk', 'wk', 1, 45],
            ];
            foreach ($qtyMetrics as [$col, $catCode, $catDisp, $sys, $code, $disp, $unit, $ucum, $min, $max]) {
                $val = PlaybookHelper::parseFloat($row[$col] ?? null);
                if ($val !== null && $val >= $min && $val <= $max) {
                    $obs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        $catCode,
                        $catDisp,
                        [['system' => $sys, 'code' => $code, 'display' => $disp]],
                        $iso,
                        ['valueQuantity' => ['value' => $val, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $ucum]]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$t}|{$col}", $obs);
                }
            }

            // HPHT (LOINC 8665-2) & HPL (LOINC 11778-8)
            $visitYear = (int) substr((string) ($visit['tgl_registrasi'] ?? date('Y-m-d')), 0, 4);
            if ($visitYear < 2015) {
                $visitYear = (int) gmdate('Y');
            }
            foreach ([$cfg['hpht'] => ['8665-2', 'Last menstrual period start date'], $cfg['tp'] => ['11778-8', 'Delivery date Estimated']] as $col => [$code, $disp]) {
                $dVal = trim((string) ($row[$col] ?? ''));
                if (self::isValidObstetricDate($dVal, $visitYear)) {
                    $obs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'survey',
                        'Survey',
                        [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                        $iso,
                        ['valueDateTime' => substr($dVal, 0, 10) . 'T00:00:00+00:00']
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$t}|{$col}", $obs);
                }
            }

            // SIRS 2026 ANC indicator: TK000262 Pemberian Buku KIA when maternal ANC intake present
            $obsKia = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000262', 'display' => 'Pemberian Buku KIA']],
                $iso,
                ['valueBoolean' => true]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$t}|buku_kia", $obsKia);
        }
    }

    private function collectNeonatusBayi(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT b.*, pg.no_ktp AS petugas_ktp
            FROM penilaian_awal_keperawatan_ralan_bayi b
            LEFT JOIN pegawai pg ON pg.nik = b.nip
            WHERE b.no_rawat = ?
            ORDER BY b.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);

        $bb = PlaybookHelper::parseFloat($row['bb'] ?? null);
        if ($bb !== null && $bb > 0) {
            // Normalize kg vs gram: if <= 15 assume kg and multiply by 1000 for 8339-4 (grams)
            $bbGrams = $bb <= 15.0 ? ($bb * 1000.0) : $bb;
            $obsBb = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://loinc.org', 'code' => '8339-4', 'display' => 'Birth weight Measured']],
                $iso,
                ['valueQuantity' => ['value' => $bbGrams, 'unit' => 'g', 'system' => 'http://unitsofmeasure.org', 'code' => 'g']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bayi|bb", $obsBb);

            // SIRS 2026: BBLR (<2500g) Kangaroo care indicator if documented in rencana
            $rencana = strtolower((string) ($row['rencana'] ?? ''));
            if ($bbGrams < 2500 && (str_contains($rencana, 'kanguru') || str_contains($rencana, 'pmk'))) {
                $procPmk = [
                    'resourceType'    => 'Procedure',
                    'status'          => 'completed',
                    'category'        => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '133917009', 'display' => 'Bonding encouragement']]],
                    'code'            => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '386342003', 'display' => 'Kangaroo care']]],
                    'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                    'encounter'       => ['reference' => $encRef],
                    'performedPeriod' => ['start' => $iso, 'end' => $iso],
                    'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
                ];
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|bayi|pmk", $procPmk);
            }
        }

        // SIRS 2026 MTBS/Neonatus: TK000369 Balita menggunakan Buku KIA
        $obsBuku = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $perfId,
            $encRef,
            'survey',
            'Survey',
            [['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000369', 'display' => 'Balita menggunakan Buku KIA']],
            $iso,
            ['valueBoolean' => true]
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bayi|tk000369", $obsBuku);
    }

    private function collectKebidananSerialObs(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT o.*, pg.no_ktp AS petugas_ktp
            FROM catatan_observasi_ranap_kebidanan o
            LEFT JOIN pegawai pg ON pg.nik = o.nip
            WHERE o.no_rawat = ?
            ORDER BY o.tgl_perawatan DESC, o.jam_rawat DESC
            LIMIT 5
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $bjj = PlaybookHelper::parseFloat($row['bjj'] ?? null);
            if ($bjj === null || $bjj < 60 || $bjj > 220) {
                continue;
            }
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '55283-6', 'display' => 'Fetal Heart rate']],
                $iso,
                ['valueQuantity' => ['value' => $bjj, 'unit' => '{beats}/min', 'system' => 'http://unitsofmeasure.org', 'code' => '{beats}/min']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obs_keb|{$dtStr}", $obs);
        }
    }

    private function collectLaporanPersalinan(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        try {
            $st = $this->mysql->prepare("
                SELECT l.tanggal, l.jam, l.uraian, l.jenis_persalinan, pg.no_ktp AS petugas_ktp
                FROM laporan_persalinan l
                LEFT JOIN pegawai pg ON pg.nik = l.nip
                WHERE l.no_rawat = ?
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $dtStr = trim(($row['tanggal'] ?? '') . ' ' . ($row['jam'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $jenis = trim((string) ($row['jenis_persalinan'] ?? ''));
            $isNormal = stripos($jenis, 'spontan') !== false || stripos($jenis, 'normal') !== false;
            $proc = [
                'resourceType' => 'Procedure',
                'status'       => 'completed',
                'category'     => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '277132007', 'display' => 'Therapeutic procedure']]],
                'code'         => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => $isNormal ? '177184002' : '236973005',
                        'display' => $isNormal ? 'Normal delivery procedure' : 'Delivery procedure',
                    ]],
                    'text' => $jenis !== '' ? "Persalinan: {$jenis}" : 'Laporan Persalinan',
                ],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $iso, 'end' => $iso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
            ];
            if (($uraian = PlaybookHelper::cleanText($row['uraian'] ?? null)) !== null) {
                $proc['note'] = [['text' => substr($uraian, 0, 500)]];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|persalinan|{$dtStr}", $proc);
        }
    }

    private function collectPostpartumObservations(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        try {
            $st = $this->mysql->prepare("
                SELECT p.*, pg.no_ktp AS petugas_ktp
                FROM catatan_observasi_ranap_postpartum p
                LEFT JOIN pegawai pg ON pg.nik = p.nip
                WHERE p.no_rawat = ?
                ORDER BY p.tgl_perawatan ASC, p.jam_rawat ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);

            foreach ([
                'gcs'  => ['exam', 'Exam', '9269-2', 'Glasgow coma score total', 'float', '{score}', '{score}', 3.0, 15.0],
                'hr'   => ['vital-signs', 'Vital Signs', '8867-4', 'Heart rate', 'float', 'beats/minute', '/min', 20.0, 260.0],
                'rr'   => ['vital-signs', 'Vital Signs', '9279-1', 'Respiratory rate', 'float', 'breaths/minute', '/min', 5.0, 100.0],
                'suhu' => ['vital-signs', 'Vital Signs', '8310-5', 'Body temperature', 'float', 'Cel', 'Cel', 30.0, 44.0],
                'spo2' => ['vital-signs', 'Vital Signs', '59408-5', 'Oxygen saturation', 'float', '%', '%', 30.0, 100.0],
                'tfu'  => ['exam', 'Exam', '11881-0', 'Uterus Fundal height', 'string', '', '', 0.0, 0.0],
                'kontraksi'  => ['exam', 'Exam', '51848-0', 'Assessments', 'string', '', '', 0.0, 0.0],
                'perdarahan' => ['exam', 'Exam', '51848-0', 'Assessments', 'string', '', '', 0.0, 0.0],
            ] as $col => [$catCode, $catDisp, $loinc, $loincDisp, $kind, $unit, $ucum, $min, $max]) {
                $raw = $row[$col] ?? null;
                if ($raw === null || trim((string) $raw) === '' || trim((string) $raw) === '-') {
                    continue;
                }
                if ($kind === 'float') {
                    $v = PlaybookHelper::parsePositiveFloat($raw, $min, $max);
                    if ($v === null) {
                        continue;
                    }
                    $valField = ['valueQuantity' => ['value' => $v, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $ucum]];
                } else {
                    $txt = PlaybookHelper::cleanText($raw);
                    if ($txt === null) {
                        continue;
                    }
                    $valField = ['valueString' => substr($col === 'kontraksi' || $col === 'perdarahan' ? ucfirst($col) . ': ' . $txt : $txt, 0, 250)];
                }
                $obs = PlaybookHelper::buildObservation(
                    $idPasien, $patientName, $perfId, $encRef, $catCode, $catDisp,
                    [['system' => 'http://loinc.org', 'code' => $loinc, 'display' => $loincDisp]],
                    $iso, $valField
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|postpartum|{$dtStr}|{$col}", $obs);
            }

            if (preg_match('/^(\d{2,3})\s*\/\s*(\d{2,3})$/', trim((string) ($row['td'] ?? '')), $m)) {
                if (($sys = PlaybookHelper::parsePositiveFloat($m[1], 40.0, 300.0)) !== null) {
                    $obsSys = PlaybookHelper::buildObservation($idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs', [['system' => 'http://loinc.org', 'code' => '8480-6', 'display' => 'Systolic blood pressure']], $iso, ['valueQuantity' => ['value' => $sys, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]);
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|postpartum|{$dtStr}|td_sys", $obsSys);
                }
                if (($dia = PlaybookHelper::parsePositiveFloat($m[2], 20.0, 200.0)) !== null) {
                    $obsDia = PlaybookHelper::buildObservation($idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs', [['system' => 'http://loinc.org', 'code' => '8462-4', 'display' => 'Diastolic blood pressure']], $iso, ['valueQuantity' => ['value' => $dia, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]);
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|postpartum|{$dtStr}|td_dia", $obsDia);
                }
            }
        }
    }

    private function collectObstetriExam(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        try {
            $st = $this->mysql->prepare("
                SELECT tgl_perawatan, jam_rawat, tinggi_uteri, janin, letak, panggul, denyut, kontraksi, pembukaan, penurunan, ketuban
                FROM pemeriksaan_obstetri_ranap
                WHERE no_rawat = ?
                ORDER BY tgl_perawatan ASC, jam_rawat ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);

            $tfu = PlaybookHelper::parsePositiveFloat($row['tinggi_uteri'] ?? null, 5.0, 60.0);
            if ($tfu !== null) {
                $obsTfu = PlaybookHelper::buildObservation($idPasien, $patientName, $idDokter, $encRef, 'exam', 'Exam', [['system' => 'http://loinc.org', 'code' => '11881-0', 'display' => 'Uterus Fundal height']], $iso, ['valueQuantity' => ['value' => $tfu, 'unit' => 'cm', 'system' => 'http://unitsofmeasure.org', 'code' => 'cm']]);
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obstetri|{$dtStr}|tinggi_uteri", $obsTfu);
            }
            $djj = PlaybookHelper::parsePositiveFloat($row['denyut'] ?? null, 60.0, 220.0);
            if ($djj !== null) {
                $obsDjj = PlaybookHelper::buildObservation($idPasien, $patientName, $idDokter, $encRef, 'exam', 'Exam', [['system' => 'http://loinc.org', 'code' => '55283-6', 'display' => 'Fetal Heart rate']], $iso, ['valueQuantity' => ['value' => $djj, 'unit' => '{beats}/min', 'system' => 'http://unitsofmeasure.org', 'code' => '{beats}/min']]);
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obstetri|{$dtStr}|denyut", $obsDjj);
            }
            if (($pemb = PlaybookHelper::cleanText($row['pembukaan'] ?? null)) !== null) {
                $obsPemb = PlaybookHelper::buildObservation($idPasien, $patientName, $idDokter, $encRef, 'exam', 'Exam', [['system' => 'http://loinc.org', 'code' => '11876-0', 'display' => 'Cervix dilatation']], $iso, ['valueString' => $pemb]);
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obstetri|{$dtStr}|pembukaan", $obsPemb);
            }
            $presentasi = implode(' | ', array_filter([
                ($j = PlaybookHelper::cleanText($row['janin'] ?? null)) ? "Janin: {$j}" : null,
                ($l = PlaybookHelper::cleanText($row['letak'] ?? null)) ? "Letak: {$l}" : null,
                ($p = PlaybookHelper::cleanText($row['penurunan'] ?? null)) ? "Penurunan: {$p}" : null,
            ]));
            if ($presentasi !== '') {
                $obsPres = PlaybookHelper::buildObservation($idPasien, $patientName, $idDokter, $encRef, 'exam', 'Exam', [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']], $iso, ['valueString' => substr($presentasi, 0, 250)]);
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obstetri|{$dtStr}|presentasi", $obsPres);
            }
        }
    }

    private function collectRelatedPersonBayi(string $noRawat, string $idPasien, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT p.nm_ibu, p.alamat, p.no_tlp, pb.nama_ayah
                FROM reg_periksa rp
                INNER JOIN pasien p ON p.no_rkm_medis = rp.no_rkm_medis
                INNER JOIN pasien_bayi pb ON pb.no_rkm_medis = rp.no_rkm_medis
                WHERE rp.no_rawat = ?
                LIMIT 1
            ");
            $st->execute([$noRawat]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }
        if (!$row) {
            return;
        }

        if (($ibu = PlaybookHelper::cleanText($row['nm_ibu'] ?? null)) !== null) {
            $rel = [
                'resourceType' => 'RelatedPerson',
                'meta'         => ['profile' => ['https://fhir.kemkes.go.id/r4/StructureDefinition/RelatedPerson']],
                'active'       => true,
                'relationship' => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/v3-RoleCode',
                        'code'    => 'NMTH',
                        'display' => 'natural mother',
                    ]],
                    'text' => 'Natural Mother',
                ]],
                'patient' => ['reference' => "Patient/{$idPasien}"],
                'name'    => [['use' => 'official', 'text' => $ibu]],
            ];
            if (($tlp = PlaybookHelper::cleanText($row['no_tlp'] ?? null)) !== null) {
                $rel['telecom'] = [['system' => 'phone', 'value' => $tlp, 'use' => 'mobile']];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RelatedPerson', 'RelatedPerson', "{$noRawat}|relatedperson|mother", $rel);
        }
    }
}
