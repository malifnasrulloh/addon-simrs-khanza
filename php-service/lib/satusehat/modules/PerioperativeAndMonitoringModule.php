<?php

declare(strict_types=1);

/**
 * PerioperativeAndMonitoringModule — Wave 4 clinical monitoring, anesthesia/perioperative,
 * neonatus EWS, fall risks, GDS, nutrition monitoring, PSI & internal referrals.
 *
 * Maps `siknu` tables:
 *  - penilaian_pre_anestesi, skor_aldrette_pasca_anestesi, skor_bromage_pasca_anestesi,
 *    checklist_pre_operasi, checklist_post_operasi -> Composition (84061-1) + vitals/evaluation Observations
 *  - pemantauan_ews_neonatus -> Observation (exam, limit 12/visit)
 *  - penilaian_risiko_jatuh_neonatus, penilaian_lanjutan_resiko_jatuh_lansia -> Observation + RiskAssessment
 *  - monitoring_asuhan_gizi -> Observation (41829006 Dietary finding)
 *  - catatan_cek_gds -> Observation (2339-0 Glucose in Blood, mg/dL)
 *  - skrining_pneumonia_severity_index -> Observation + RiskAssessment (709510001)
 *  - rujukan_internal_poli -> ServiceRequest (3457005 Patient referral w/ mapped Practitioner & Location)
 */
final class PerioperativeAndMonitoringModule implements PlaybookModuleInterface
{
    private \PDO $mysql;
    private \SatuSehatDatabase $db;
    private \SatuSehatConfig $config;
    private \OrchestratorStateStore $stateStore;

    public function __construct(
        \PDO $mysql,
        \SatuSehatDatabase $db,
        \SatuSehatConfig $config,
        \OrchestratorStateStore $stateStore
    ) {
        $this->mysql = $mysql;
        $this->db = $db;
        $this->config = $config;
        $this->stateStore = $stateStore;
    }

    public function moduleKey(): string
    {
        return 'perioperative_monitoring';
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

        $this->collectAnesthesiaAndChecklist($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectEwsNeonatus($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectFallRisks($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectNutritionMonitoring($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectGdsSerial($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectPneumoniaSeverityIndex($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectInternalReferrals($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectPewsDewasa($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectPewsAnak($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectMeowsObstetri($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectManajemenNyeri($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectObservasiRanap($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectAnesthesiaAndChecklist(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $sections = [];
        $compIso = null;
        $authorId = $idDokter;

        // 1. Pre-Anestesi
        $stPre = $this->mysql->prepare("
            SELECT p.*, pg.no_ktp AS dokter_ktp
            FROM penilaian_pre_anestesi p
            LEFT JOIN pegawai pg ON pg.nik = p.kd_dokter
            WHERE p.no_rawat = ?
            ORDER BY p.tanggal DESC LIMIT 1
        ");
        $stPre->execute([$noRawat]);
        if ($pre = $stPre->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($pre['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $compIso = $compIso ?? $iso;
            $authorId = PlaybookHelper::resolvePractitionerId($this->db, $pre['dokter_ktp'] ?? '', $idDokter);
            $parts = array_filter([
                PlaybookHelper::cleanText($pre['diagnosa'] ?? null) ? "Diagnosa: {$pre['diagnosa']}" : null,
                PlaybookHelper::cleanText($pre['rencana_tindakan'] ?? null) ? "Tindakan: {$pre['rencana_tindakan']}" : null,
                PlaybookHelper::cleanText($pre['asa'] ?? null) ? "ASA: {$pre['asa']}" : null,
                PlaybookHelper::cleanText($pre['rencana_anestesi'] ?? null) ? "Teknik: {$pre['rencana_anestesi']}" : null,
                PlaybookHelper::cleanText($pre['puasa'] ?? null) ? "Puasa: {$pre['puasa']}" : null,
            ]);
            if ($parts !== []) {
                $sections[] = [
                    'title' => 'Asesmen Pra-Anestesi',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '59774-0', 'display' => 'Anesthesia']]],
                    'text'  => PlaybookHelper::xhtmlDiv(implode(' | ', $parts)),
                ];
            }
            $vitalDefs = [
                'tb'         => ['8302-2', 'Body height', 'cm', 'cm', 30.0, 250.0],
                'bb'         => ['29463-7', 'Body weight', 'kg', 'kg', 0.3, 350.0],
                'nadi'       => ['8867-4', 'Heart rate', 'beats/minute', '/min', 20.0, 260.0],
                'pernapasan' => ['9279-1', 'Respiratory rate', 'breaths/minute', '/min', 5.0, 100.0],
                'suhu'       => ['8310-5', 'Body temperature', 'Cel', 'Cel', 30.0, 44.0],
            ];
            foreach ($vitalDefs as $col => [$code, $disp, $unit, $ucum, $min, $max]) {
                $v = PlaybookHelper::parsePositiveFloat($pre[$col] ?? null, $min, $max);
                if ($v !== null) {
                    $obs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $authorId,
                        $encRef,
                        'vital-signs',
                        'Vital Signs',
                        [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                        $iso,
                        ['valueQuantity' => ['value' => $v, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $ucum]]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|preanes|{$col}", $obs);
                }
            }
        }

        // 2. Aldrette & Bromage Pasca-Anestesi
        $stAld = $this->mysql->prepare("SELECT a.*, pg.no_ktp AS dokter_ktp FROM skor_aldrette_pasca_anestesi a LEFT JOIN pegawai pg ON pg.nik = a.kd_dokter WHERE a.no_rawat = ? ORDER BY a.tanggal DESC LIMIT 1");
        $stAld->execute([$noRawat]);
        if ($ald = $stAld->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($ald['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $compIso = $iso;
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $ald['dokter_ktp'] ?? '', $authorId);
            $score = (int) ($ald['penilaian_totalnilai'] ?? 0);
            $summary = "Aldrette Total Skor={$score}" . (PlaybookHelper::cleanText($ald['keluar'] ?? null) ? " | Keluar: {$ald['keluar']}" : '');
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']],
                $iso,
                ['valueString' => $summary]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|aldrette", $obs);
            $sections[] = [
                'title' => 'Pemulihan Pasca Anestesi (Aldrette)',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']]],
                'text'  => PlaybookHelper::xhtmlDiv($summary . (PlaybookHelper::cleanText($ald['instruksi'] ?? null) ? " | Instruksi: {$ald['instruksi']}" : '')),
            ];
        }

        $stBro = $this->mysql->prepare("SELECT b.*, pg.no_ktp AS dokter_ktp FROM skor_bromage_pasca_anestesi b LEFT JOIN pegawai pg ON pg.nik = b.kd_dokter WHERE b.no_rawat = ? ORDER BY b.tanggal DESC LIMIT 1");
        $stBro->execute([$noRawat]);
        if ($bro = $stBro->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($bro['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $compIso = $compIso ?? $iso;
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $bro['dokter_ktp'] ?? '', $authorId);
            $score = (int) ($bro['penilaian_nilai1'] ?? 0);
            $summary = "Bromage Skor={$score} (" . ($bro['penilaian_skala1'] ?? '-') . ")" . (PlaybookHelper::cleanText($bro['keluar'] ?? null) ? " | Keluar: {$bro['keluar']}" : '');
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']],
                $iso,
                ['valueString' => $summary]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bromage", $obs);
            $sections[] = [
                'title' => 'Pemulihan Anestesi Regional (Bromage)',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']]],
                'text'  => PlaybookHelper::xhtmlDiv($summary),
            ];
        }

        // 3. Checklist Pre & Post Operasi narrative sections
        foreach ([
            ['checklist_pre_operasi', 'Checklist Pre Operasi', '59772-4', 'Planned procedure'],
            ['checklist_post_operasi', 'Checklist Post Operasi', '29554-3', 'Procedure Narrative'],
        ] as [$tbl, $title, $secCode, $secDisp]) {
            $stChk = $this->mysql->prepare("SELECT tanggal, tindakan, keadaan_umum FROM {$tbl} WHERE no_rawat = ? ORDER BY tanggal DESC LIMIT 1");
            $stChk->execute([$noRawat]);
            if ($chk = $stChk->fetch(\PDO::FETCH_ASSOC)) {
                $compIso = $compIso ?? PlaybookHelper::toUtcIso($chk['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
                $txt = trim(($chk['tindakan'] ?? 'Operasi') . ' | Keadaan umum: ' . ($chk['keadaan_umum'] ?? '-'));
                $sections[] = [
                    'title' => $title,
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => $secCode, 'display' => $secDisp]]],
                    'text'  => PlaybookHelper::xhtmlDiv($txt),
                ];
            }
        }

        if ($sections !== [] && $compIso !== null) {
            $comp = [
                'resourceType' => 'Composition',
                'identifier'   => [
                    'system' => "http://sys-ids.kemkes.go.id/composition/{$this->config->orgId}",
                    'value'  => "{$noRawat}|anestesi",
                ],
                'status'    => 'final',
                'type'      => ['coding' => [['system' => 'http://loinc.org', 'code' => '84061-1', 'display' => 'Anesthesiology Postoperative evaluation and management note']]],
                'title'     => 'Catatan Sedasi, Anestesi & Perioperatif - ' . $noRawat,
                'date'      => $compIso,
                'subject'   => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter' => ['reference' => $encRef],
                'author'    => [['reference' => "Practitioner/{$authorId}"]],
                'attester'  => [['mode' => 'legal', 'time' => $compIso, 'party' => ['reference' => "Practitioner/{$authorId}"]]],
                'custodian' => ['reference' => "Organization/{$this->config->orgId}"],
                'section'   => $sections,
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Composition', 'Composition', "{$noRawat}|anestesi_comp", $comp);
        }
    }

    private function collectEwsNeonatus(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT e.tanggal, e.skor_total, e.parameter_total, e.code_blue, pg.no_ktp AS petugas_ktp
            FROM pemantauan_ews_neonatus e
            LEFT JOIN pegawai pg ON pg.nik = e.nip
            WHERE e.no_rawat = ?
            ORDER BY e.tanggal ASC
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $tgl = (string) ($row['tanggal'] ?? $idx);
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $skor = PlaybookHelper::parseFloat($row['skor_total'] ?? null);
            if ($skor === null) {
                continue;
            }
            $noteTxt = 'EWS Neonatus: ' . ($row['parameter_total'] ?? '-') . ' | Code Blue: ' . ($row['code_blue'] ?? 'Tidak');
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']],
                $iso,
                [
                    'valueQuantity' => ['value' => $skor, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'],
                    'note'          => [['text' => $noteTxt]],
                ]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|ews_neo|{$tgl}", $obs);
        }
    }

    private function collectFallRisks(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        // Lansia / Geriatri lanjutan (Morse score)
        $stL = $this->mysql->prepare("
            SELECT l.tanggal, l.penilaian_jatuhmorse_totalnilai, l.hasil_skrining, l.saran, pg.no_ktp AS petugas_ktp
            FROM penilaian_lanjutan_resiko_jatuh_lansia l
            LEFT JOIN pegawai pg ON pg.nik = l.nip
            WHERE l.no_rawat = ?
            ORDER BY l.tanggal DESC LIMIT 1
        ");
        $stL->execute([$noRawat]);
        if ($row = $stL->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $score = (int) ($row['penilaian_jatuhmorse_totalnilai'] ?? 0);
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '59461-4', 'display' => 'Fall risk level [Morse Fall Scale]']],
                $iso,
                ['valueQuantity' => ['value' => $score, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|morse_lansia", $obs);
            $ra = PlaybookHelper::buildRiskAssessment(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                $iso,
                (string) ($row['hasil_skrining'] ?? 'Risiko Jatuh Lansia'),
                $score >= 45 ? 'high' : ($score >= 25 ? 'moderate' : 'low'),
                $row['saran'] ?? null
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RiskAssessment', 'RiskAssessment', "{$noRawat}|ra_lansia", $ra);
        }

        // Neonatus Fall Risk Prevention Checklist
        $stN = $this->mysql->prepare("
            SELECT n.tanggal, n.evaluasi1, n.evaluasi2, n.evaluasi3, pg.no_ktp AS petugas_ktp
            FROM penilaian_risiko_jatuh_neonatus n
            LEFT JOIN pegawai pg ON pg.nik = n.nip
            WHERE n.no_rawat = ?
            ORDER BY n.tanggal DESC LIMIT 1
        ");
        $stN->execute([$noRawat]);
        if ($row = $stN->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $eval = implode('; ', array_filter([
                PlaybookHelper::cleanText($row['evaluasi1'] ?? null),
                PlaybookHelper::cleanText($row['evaluasi2'] ?? null),
                PlaybookHelper::cleanText($row['evaluasi3'] ?? null),
            ]));
            $ra = PlaybookHelper::buildRiskAssessment(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                $iso,
                'Risiko Jatuh Neonatus',
                'low',
                $eval !== '' ? $eval : 'Pencegahan risiko jatuh neonatus dilaksanakan'
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RiskAssessment', 'RiskAssessment', "{$noRawat}|ra_neonatus", $ra);
        }
    }

    private function collectNutritionMonitoring(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT m.tanggal, m.monitoring, m.evaluasi, pg.no_ktp AS petugas_ktp
            FROM monitoring_asuhan_gizi m
            LEFT JOIN pegawai pg ON pg.nik = m.nip
            WHERE m.no_rawat = ?
            ORDER BY m.tanggal ASC LIMIT 5
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $mon = PlaybookHelper::cleanText($row['monitoring'] ?? null);
            $eva = PlaybookHelper::cleanText($row['evaluasi'] ?? null);
            if ($mon === null && $eva === null) {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $txt = trim(implode(' | ', array_filter([$mon ? "Monitoring: {$mon}" : null, $eva ? "Evaluasi: {$eva}" : null])));
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://snomed.info/sct', 'code' => '41829006', 'display' => 'Dietary finding']],
                $iso,
                ['valueString' => substr($txt, 0, 500)]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mon_gizi|{$idx}", $obs);
        }
    }

    private function collectGdsSerial(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT c.tgl_perawatan, c.jam_rawat, c.gdp, c.insulin, c.obat_gula, pg.no_ktp AS petugas_ktp
            FROM catatan_cek_gds c
            LEFT JOIN pegawai pg ON pg.nik = c.nip
            WHERE c.no_rawat = ?
            ORDER BY c.tgl_perawatan ASC, c.jam_rawat ASC LIMIT 12
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $gds = PlaybookHelper::parsePositiveFloat($row['gdp'] ?? null, 15.0, 1500.0);
            if ($gds === null) {
                continue;
            }
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $extra = ['valueQuantity' => ['value' => $gds, 'unit' => 'mg/dL', 'system' => 'http://unitsofmeasure.org', 'code' => 'mg/dL']];
            $noteParts = array_filter([
                PlaybookHelper::cleanText($row['insulin'] ?? null) ? "Insulin: {$row['insulin']}" : null,
                PlaybookHelper::cleanText($row['obat_gula'] ?? null) ? "Obat gula: {$row['obat_gula']}" : null,
            ]);
            if ($noteParts !== []) {
                $extra['note'] = [['text' => implode(' | ', $noteParts)]];
            }
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'laboratory',
                'Laboratory',
                [['system' => 'http://loinc.org', 'code' => '2339-0', 'display' => 'Glucose [Mass/volume] in Blood']],
                $iso,
                $extra
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|gds|{$dtStr}|{$idx}", $obs);
        }
    }

    private function collectPneumoniaSeverityIndex(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT s.tanggal, s.total_skor, s.kelas, s.skor_interpretasi, s.mortalitas, s.rekomendasi, pg.no_ktp AS petugas_ktp
            FROM skrining_pneumonia_severity_index s
            LEFT JOIN pegawai pg ON pg.nik = s.nip
            WHERE s.no_rawat = ?
            ORDER BY s.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            $skor = PlaybookHelper::parseFloat($row['total_skor'] ?? null);
            if ($skor === null) {
                return;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $kelas = (string) ($row['kelas'] ?? '');
            $riskLevel = (str_contains(strtoupper($kelas), 'IV') || str_contains(strtoupper($kelas), 'V') || $skor > 90)
                ? 'high'
                : ($skor > 70 ? 'moderate' : 'low');

            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']],
                $iso,
                [
                    'valueQuantity' => ['value' => $skor, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'],
                    'note'          => [['text' => "PSI Kelas {$kelas}: " . ($row['skor_interpretasi'] ?? '-') . ' (Mortalitas ' . ($row['mortalitas'] ?? '-') . ')']],
                ]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|psi", $obs);
            $ra = PlaybookHelper::buildRiskAssessment(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                $iso,
                "Pneumonia Severity Index Kelas {$kelas} (Skor {$skor})",
                $riskLevel,
                $row['rekomendasi'] ?? null
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RiskAssessment', 'RiskAssessment', "{$noRawat}|ra_psi", $ra);
        }
    }

    private function collectInternalReferrals(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT ri.kd_dokter, ri.kd_poli, pg.no_ktp AS dokter_ktp, pol.nm_poli, smlr.id_lokasi_satusehat
            FROM rujukan_internal_poli ri
            LEFT JOIN pegawai pg ON pg.nik = ri.kd_dokter
            LEFT JOIN poliklinik pol ON pol.kd_poli = ri.kd_poli
            LEFT JOIN satu_sehat_mapping_lokasi_ralan smlr ON smlr.kd_poli = ri.kd_poli
            WHERE ri.no_rawat = ?
            LIMIT 3
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $ktp = trim((string) ($row['dokter_ktp'] ?? ''));
            $perfId = ($ktp !== '' && $ktp !== '-') ? $this->db->getIhsPractitioner($ktp) : null;
            if ($perfId === null || trim((string) $perfId) === '' || trim((string) $perfId) === '-') {
                continue; // Do not emit ServiceRequest if target Practitioner IHS is unresolved (Rule 10377)
            }
            $perfId = trim((string) $perfId);
            $locId = trim((string) ($row['id_lokasi_satusehat'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($visit['tgl_registrasi'] ?? null);
            $sr = [
                'resourceType' => 'ServiceRequest',
                'status'       => 'active',
                'intent'       => 'order',
                'category'     => [[
                    'coding' => [['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral']],
                ]],
                'code' => [
                    'coding' => [['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral']],
                    'text'   => 'Konsul Internal ' . ($row['nm_poli'] ?? $row['kd_poli'] ?? ''),
                ],
                'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'          => ['reference' => $encRef],
                'occurrenceDateTime' => $iso,
                'requester'          => ['reference' => "Practitioner/{$idDokter}"],
                'performer'          => [['reference' => "Practitioner/{$perfId}"]],
            ];
            if ($locId !== '' && $locId !== '-') {
                $sr['locationReference'] = [['reference' => "Location/{$locId}"]];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ServiceRequest', 'ServiceRequest', "{$noRawat}|rujuk_internal|{$row['kd_poli']}|{$idx}", $sr);
        }
    }

    /**
     * Emit separate Observation items per clinical parameter / score without per-visit row caps.
     *
     * @param array<string,array{key:string,cat:array{string,string},loinc:array{string,string},kind:string,unit?:string,ucum?:string,min?:float,max?:float}> $paramDefs
     */
    private function emitMonitoringParams(
        string $noRawat,
        string $prefix,
        string $dtStr,
        string $iso,
        string $idPasien,
        string $patientName,
        string $perfId,
        string $encRef,
        array $row,
        array $paramDefs,
        callable $routeItem
    ): void {
        foreach ($paramDefs as $col => $def) {
            $raw = $row[$col] ?? null;
            if ($raw === null || trim((string) $raw) === '' || trim((string) $raw) === '-') {
                continue;
            }
            $valField = null;
            if ($def['kind'] === 'score') {
                $num = PlaybookHelper::parseFloat($raw);
                if ($num === null || $num < 0) {
                    continue;
                }
                $valField = ['valueQuantity' => ['value' => $num, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']];
            } elseif ($def['kind'] === 'qty') {
                $num = PlaybookHelper::parsePositiveFloat($raw, $def['min'] ?? 0.01, $def['max'] ?? 100000.0);
                if ($num === null) {
                    continue;
                }
                $valField = ['valueQuantity' => ['value' => $num, 'unit' => $def['unit'] ?? '', 'system' => 'http://unitsofmeasure.org', 'code' => $def['ucum'] ?? '']];
            } else {
                $txt = PlaybookHelper::cleanText($raw);
                if ($txt === null) {
                    continue;
                }
                $valField = ['valueString' => substr($txt, 0, 250)];
            }

            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                $def['cat'][0],
                $def['cat'][1],
                [['system' => 'http://loinc.org', 'code' => $def['loinc'][0], 'display' => $def['loinc'][1]]],
                $iso,
                $valField
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$prefix}|{$dtStr}|{$def['key']}", $obs);
        }
    }

    private function collectPewsDewasa(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT p.*, pg.no_ktp AS petugas_ktp
                FROM pemantauan_pews_dewasa p
                LEFT JOIN pegawai pg ON pg.nik = p.nip
                WHERE p.no_rawat = ?
                ORDER BY p.tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $defs = [
            'parameter_laju_respirasi'       => ['key' => 'rr',        'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['9279-1',  'Respiratory rate'],                        'kind' => 'string'],
            'parameter_saturasi_oksigen'     => ['key' => 'spo2',      'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['59408-5', 'Oxygen saturation in Arterial blood by Pulse oximetry'], 'kind' => 'string'],
            'parameter_suplemen_oksigen'     => ['key' => 'o2_sup',    'cat' => ['exam', 'Exam'],               'loinc' => ['3150-0',  'Inhaled oxygen concentration'],            'kind' => 'string'],
            'parameter_temperatur'           => ['key' => 'temp',      'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8310-5',  'Body temperature'],                        'kind' => 'string'],
            'parameter_tekanan_darah_sistolik' => ['key' => 'sbp',     'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8480-6',  'Systolic blood pressure'],                 'kind' => 'string'],
            'parameter_frekuensi_jantung'    => ['key' => 'hr',        'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8867-4',  'Heart rate'],                              'kind' => 'string'],
            'parameter_kesadaran'            => ['key' => 'avpu',      'cat' => ['exam', 'Exam'],               'loinc' => ['80288-4', 'Level of responsiveness'],                 'kind' => 'string'],
            'skor_total'                     => ['key' => 'skor_total','cat' => ['survey', 'Survey'],           'loinc' => ['51848-0', 'Assessments'],                             'kind' => 'score'],
            'gds'                            => ['key' => 'gds',       'cat' => ['exam', 'Exam'],               'loinc' => ['2339-0',  'Glucose [Mass/volume] in Blood'],        'kind' => 'qty', 'unit' => 'mg/dL', 'ucum' => 'mg/dL', 'min' => 10.0, 'max' => 1500.0],
            'skor_nyeri'                     => ['key' => 'nyeri',     'cat' => ['survey', 'Survey'],           'loinc' => ['72514-3', 'Pain severity - 0-10 verbal numeric rating [Score]'], 'kind' => 'score'],
            'urin_output'                    => ['key' => 'urin',      'cat' => ['exam', 'Exam'],               'loinc' => ['9192-6',  'Urine output'],                            'kind' => 'string'],
        ];

        foreach ($rows as $row) {
            $dtStr = trim((string) ($row['tanggal'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $this->emitMonitoringParams($noRawat, 'pews_dewasa', $dtStr, $iso, $idPasien, $patientName, $perfId, $encRef, $row, $defs, $routeItem);
        }
    }

    private function collectPewsAnak(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT p.*, pg.no_ktp AS petugas_ktp
                FROM pemantauan_pews_anak p
                LEFT JOIN pegawai pg ON pg.nik = p.nip
                WHERE p.no_rawat = ?
                ORDER BY p.tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $defs = [
            'parameter_perilaku'             => ['key' => 'perilaku',  'cat' => ['exam', 'Exam'],     'loinc' => ['80288-4', 'Level of responsiveness'], 'kind' => 'string'],
            'parameter_crt_atau_warna_kulit' => ['key' => 'crt_kulit', 'cat' => ['exam', 'Exam'],     'loinc' => ['44963-7', 'Capillary refill [Time]'], 'kind' => 'string'],
            'parameter_perespirasi'          => ['key' => 'resp',      'cat' => ['exam', 'Exam'],     'loinc' => ['9279-1',  'Respiratory rate'],        'kind' => 'string'],
            'skor_total'                     => ['key' => 'skor_total','cat' => ['survey', 'Survey'], 'loinc' => ['51848-0', 'Assessments'],             'kind' => 'score'],
        ];

        foreach ($rows as $row) {
            $dtStr = trim((string) ($row['tanggal'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $this->emitMonitoringParams($noRawat, 'pews_anak', $dtStr, $iso, $idPasien, $patientName, $perfId, $encRef, $row, $defs, $routeItem);
        }
    }

    private function collectMeowsObstetri(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT m.*, pg.no_ktp AS petugas_ktp
                FROM pemantauan_meows_obstetri m
                LEFT JOIN pegawai pg ON pg.nik = m.nip
                WHERE m.no_rawat = ?
                ORDER BY m.tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $defs = [
            'parameter_pernapasan'             => ['key' => 'rr',        'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['9279-1',  'Respiratory rate'],        'kind' => 'string'],
            'parameter_saturasi'               => ['key' => 'spo2',      'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['59408-5', 'Oxygen saturation'],       'kind' => 'string'],
            'parameter_temperatur'             => ['key' => 'temp',      'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8310-5',  'Body temperature'],        'kind' => 'string'],
            'parameter_tekanan_darah_sistole'  => ['key' => 'sbp',       'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8480-6',  'Systolic blood pressure'], 'kind' => 'string'],
            'parameter_tekanan_darah_diastole' => ['key' => 'dbp',       'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8462-4',  'Diastolic blood pressure'],'kind' => 'string'],
            'parameter_denyut_jantung'         => ['key' => 'hr',        'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8867-4',  'Heart rate'],              'kind' => 'string'],
            'parameter_kesadaran'              => ['key' => 'kesadaran', 'cat' => ['exam', 'Exam'],               'loinc' => ['80288-4', 'Level of responsiveness'], 'kind' => 'string'],
            'parameter_nyeri'                  => ['key' => 'nyeri',     'cat' => ['survey', 'Survey'],           'loinc' => ['72514-3', 'Pain severity'],           'kind' => 'string'],
            'skor_total'                       => ['key' => 'skor_total','cat' => ['survey', 'Survey'],           'loinc' => ['51848-0', 'Assessments'],             'kind' => 'score'],
        ];

        foreach ($rows as $row) {
            $dtStr = trim((string) ($row['tanggal'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $this->emitMonitoringParams($noRawat, 'meows', $dtStr, $iso, $idPasien, $patientName, $perfId, $encRef, $row, $defs, $routeItem);
        }
    }

    private function collectManajemenNyeri(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT n.*, pg.no_ktp AS petugas_ktp
                FROM pemantauan_manajemen_nyeri n
                LEFT JOIN pegawai pg ON pg.nik = n.nip
                WHERE n.no_rawat = ?
                ORDER BY n.tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $defs = [
            'skor_nyeri'                => ['key' => 'skor_nyeri',  'cat' => ['survey', 'Survey'], 'loinc' => ['72514-3', 'Pain severity - 0-10 verbal numeric rating [Score]'], 'kind' => 'score'],
            'skor_sedasi'               => ['key' => 'skor_sedasi', 'cat' => ['survey', 'Survey'], 'loinc' => ['51848-0', 'Assessments'], 'kind' => 'score'],
            'intervensi_non_farmakologi'=> ['key' => 'intervensi',  'cat' => ['exam', 'Exam'],     'loinc' => ['51848-0', 'Assessments'], 'kind' => 'string'],
        ];

        foreach ($rows as $row) {
            $dtStr = trim((string) ($row['tanggal'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $this->emitMonitoringParams($noRawat, 'nyeri', $dtStr, $iso, $idPasien, $patientName, $perfId, $encRef, $row, $defs, $routeItem);
        }
    }

    private function collectObservasiRanap(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        try {
            $st = $this->mysql->prepare("
                SELECT o.*, pg.no_ktp AS petugas_ktp
                FROM catatan_observasi_ranap o
                LEFT JOIN pegawai pg ON pg.nik = o.nip
                WHERE o.no_rawat = ?
                ORDER BY o.tgl_perawatan ASC, o.jam_rawat ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $defs = [
            'gcs'  => ['key' => 'gcs',  'cat' => ['exam', 'Exam'],               'loinc' => ['9269-2',  'Glasgow coma score total'],                           'kind' => 'qty', 'unit' => '{score}', 'ucum' => '{score}', 'min' => 3.0, 'max' => 15.0],
            'hr'   => ['key' => 'hr',   'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8867-4',  'Heart rate'],                                         'kind' => 'qty', 'unit' => 'beats/minute', 'ucum' => '/min', 'min' => 20.0, 'max' => 260.0],
            'rr'   => ['key' => 'rr',   'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['9279-1',  'Respiratory rate'],                                   'kind' => 'qty', 'unit' => 'breaths/minute', 'ucum' => '/min', 'min' => 5.0, 'max' => 100.0],
            'suhu' => ['key' => 'suhu', 'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['8310-5',  'Body temperature'],                                   'kind' => 'qty', 'unit' => 'Cel', 'ucum' => 'Cel', 'min' => 30.0, 'max' => 44.0],
            'spo2' => ['key' => 'spo2', 'cat' => ['vital-signs', 'Vital Signs'], 'loinc' => ['59408-5', 'Oxygen saturation in Arterial blood by Pulse oximetry'], 'kind' => 'qty', 'unit' => '%', 'ucum' => '%', 'min' => 30.0, 'max' => 100.0],
        ];

        foreach ($rows as $row) {
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $this->emitMonitoringParams($noRawat, 'obs_ranap', $dtStr, $iso, $idPasien, $patientName, $perfId, $encRef, $row, $defs, $routeItem);

            $tdRaw = trim((string) ($row['td'] ?? ''));
            if (preg_match('/^(\d{2,3})\s*\/\s*(\d{2,3})$/', $tdRaw, $m)) {
                $sys = PlaybookHelper::parsePositiveFloat($m[1], 40.0, 300.0);
                $dia = PlaybookHelper::parsePositiveFloat($m[2], 20.0, 200.0);
                if ($sys !== null) {
                    $obsSys = PlaybookHelper::buildObservation(
                        $idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs',
                        [['system' => 'http://loinc.org', 'code' => '8480-6', 'display' => 'Systolic blood pressure']],
                        $iso, ['valueQuantity' => ['value' => $sys, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obs_ranap|{$dtStr}|td_sys", $obsSys);
                }
                if ($dia !== null) {
                    $obsDia = PlaybookHelper::buildObservation(
                        $idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs',
                        [['system' => 'http://loinc.org', 'code' => '8462-4', 'display' => 'Diastolic blood pressure']],
                        $iso, ['valueQuantity' => ['value' => $dia, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|obs_ranap|{$dtStr}|td_dia", $obsDia);
                }
            }
        }
    }
}
