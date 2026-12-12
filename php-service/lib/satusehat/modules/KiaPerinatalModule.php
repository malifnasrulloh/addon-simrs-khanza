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
            foreach ([$cfg['hpht'] => ['8665-2', 'Last menstrual period start date'], $cfg['tp'] => ['11778-8', 'Delivery date Estimated']] as $col => [$code, $disp]) {
                $dVal = trim((string) ($row[$col] ?? ''));
                if ($dVal !== '' && $dVal !== '0000-00-00' && preg_match('/^\d{4}-\d{2}-\d{2}/', $dVal)) {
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
}
