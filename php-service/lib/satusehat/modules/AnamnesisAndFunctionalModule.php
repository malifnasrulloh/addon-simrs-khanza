<?php

declare(strict_types=1);

/**
 * AnamnesisAndFunctionalModule — 01/02/03 Anamnesis, Physical Head-to-Toe, Pain,
 * Psychological Status, Family History & Fall Risk (Morse/Humpty Dumpty).
 *
 * Maps `siknu` tables:
 *  - penilaian_medis_igd, penilaian_medis_ranap (head-to-toe, RPK, kesadaran)
 *  - penilaian_awal_keperawatan_igd, _ralan, _ranap (RPK, psiko, nyeri, jatuh)
 *  - penilaian_lanjutan_resiko_jatuh_dewasa (Morse Fall Scale LOINC 59461-4)
 *  - penilaian_lanjutan_resiko_jatuh_anak (Humpty Dumpty OC000035)
 */
final class AnamnesisAndFunctionalModule implements PlaybookModuleInterface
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
        return 'anamnesis_functional';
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

        $this->collectMedisAssessments($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectKeperawatanAssessments($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectFallRisk($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectMedisAssessments(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        foreach (['penilaian_medis_igd', 'penilaian_medis_ranap'] as $table) {
            $st = $this->mysql->prepare("
                SELECT m.*, pg.no_ktp AS dokter_ktp
                FROM {$table} m
                LEFT JOIN pegawai pg ON pg.nik = m.kd_dokter
                WHERE m.no_rawat = ?
                ORDER BY m.tanggal ASC LIMIT 1
            ");
            $st->execute([$noRawat]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);

            // FamilyMemberHistory (RPK)
            $rpk = PlaybookHelper::hasMeaningfulClinicalText($row['rpk'] ?? null);
            if ($rpk !== null) {
                $fmh = $this->buildFamilyMemberHistory($idPasien, $patientName, $iso, $rpk);
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'FamilyMemberHistory', 'FamilyMemberHistory', "{$noRawat}|fmh|{$table}", $fmh);
            }

            // Kesadaran (LOINC 67775-7)
            $kesMap = [
                'Compos Mentis' => ['code' => '248234008', 'display' => 'Mentally alert'],
                'Apatis'        => ['code' => '20602000',  'display' => 'Apathy'],
                'Somnolen'      => ['code' => '271782001', 'display' => 'Drowsy'],
                'Sopor'         => ['code' => '422768004', 'display' => 'Unresponsive'],
                'Koma'          => ['code' => '371632003', 'display' => 'Comatose'],
            ];
            $kesVal = trim((string) ($row['kesadaran'] ?? ''));
            if (isset($kesMap[$kesVal])) {
                $k = $kesMap[$kesVal];
                $obsKes = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://loinc.org', 'code' => '67775-7', 'display' => 'Level of responsiveness']],
                    $iso,
                    ['valueCodeableConcept' => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => $k['code'], 'display' => $k['display']]]]]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|kesadaran|{$table}", $obsKes);
            }

            // Head-to-Toe Physical Exam (examined regions)
            $regions = [
                'kepala'      => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
                'mata'        => ['http://loinc.org', '10197-2', 'Physical findings of Eye Narrative'],
                'gigi'        => ['http://loinc.org', '85910-8', 'Physical findings of Teeth and gum Narrative'],
                'leher'       => ['http://loinc.org', '11411-6', 'Physical findings of Neck Narrative'],
                'thoraks'     => ['http://loinc.org', '11391-0', 'Physical findings of Chest Narrative'],
                'abdomen'     => ['http://loinc.org', '10191-5', 'Physical findings of Abdomen Narrative'],
                'genital'     => ['http://loinc.org', '11400-9', 'Physical findings of Genitalia Narrative'],
                'ekstremitas' => ['http://snomed.info/sct', '116312005', 'Finding of lower limb'],
                'kulit'       => ['http://loinc.org', '10206-1', 'Physical findings of Skin Narrative'],
            ];
            $ketFisik = PlaybookHelper::cleanText($row['ket_fisik'] ?? null);
            foreach ($regions as $col => [$sys, $code, $disp]) {
                $val = trim((string) ($row[$col] ?? ''));
                if ($val === '' || $val === 'Tidak Diperiksa') {
                    continue;
                }
                $txt = $val . ($val === 'Abnormal' && $ketFisik !== null ? " ({$ketFisik})" : '');
                $obsReg = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => $sys, 'code' => $code, 'display' => $disp]],
                    $iso,
                    ['valueString' => substr($txt, 0, 500)]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|fisik|{$table}|{$col}", $obsReg);
            }
        }
    }

    private function collectKeperawatanAssessments(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $configs = [
            ['table' => 'penilaian_awal_keperawatan_igd',   'nip' => 'nip',  'psiko' => 'psikologis',          'nyeri' => 'nyeri',           'skala' => 'skala_nyeri',     'rpk' => null],
            ['table' => 'penilaian_awal_keperawatan_ralan', 'nip' => 'nip',  'psiko' => 'status_psiko',        'nyeri' => 'nyeri',           'skala' => 'skala_nyeri',     'rpk' => 'rpk'],
            ['table' => 'penilaian_awal_keperawatan_ranap', 'nip' => 'nip1', 'psiko' => 'riwayat_psiko_kondisi_psiko', 'nyeri' => 'penilaian_nyeri', 'skala' => 'penilaian_nyeri_skala', 'rpk' => 'rpk'],
        ];

        foreach ($configs as $cfg) {
            $t = $cfg['table'];
            $st = $this->mysql->prepare("
                SELECT a.*, pg.no_ktp AS petugas_ktp
                FROM {$t} a
                LEFT JOIN pegawai pg ON pg.nik = a.{$cfg['nip']}
                WHERE a.no_rawat = ?
                ORDER BY a.tanggal ASC LIMIT 1
            ");
            $st->execute([$noRawat]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);

            if ($cfg['rpk'] !== null) {
                $rpk = PlaybookHelper::hasMeaningfulClinicalText($row[$cfg['rpk']] ?? null);
                if ($rpk !== null) {
                    $fmh = $this->buildFamilyMemberHistory($idPasien, $patientName, $iso, $rpk);
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'FamilyMemberHistory', 'FamilyMemberHistory', "{$noRawat}|fmh|{$t}", $fmh);
                }
            }

            // Psychological status (LOINC 8693-4)
            $psikoRaw = trim((string) ($row[$cfg['psiko']] ?? ''));
            if ($psikoRaw !== '') {
                $psikoCode = in_array($psikoRaw, ['Tidak Ada Masalah', 'Tenang'], true)
                    ? ['code' => '409068001', 'display' => 'Normal emotional state']
                    : ['code' => '17326005',  'display' => 'Anxiety / emotional finding'];
                $obsPsiko = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'survey',
                    'Survey',
                    [['system' => 'http://loinc.org', 'code' => '8693-4', 'display' => 'Mental Status']],
                    $iso,
                    ['valueCodeableConcept' => [
                        'coding' => [['system' => 'http://snomed.info/sct', 'code' => $psikoCode['code'], 'display' => $psikoCode['display']]],
                        'text'   => $psikoRaw,
                    ]]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|psiko|{$t}", $obsPsiko);
            }

            // Pain Assessment (SNOMED 22253000 + NRS 1172399009)
            $nyeriFlag = trim((string) ($row[$cfg['nyeri']] ?? ''));
            if ($nyeriFlag !== '') {
                $hasPain = $nyeriFlag !== 'Tidak Ada Nyeri';
                $obsPain = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'survey',
                    'Survey',
                    [['system' => 'http://snomed.info/sct', 'code' => '22253000', 'display' => 'Pain']],
                    $iso,
                    ['valueBoolean' => $hasPain]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|pain|{$t}", $obsPain);

                if ($hasPain && isset($row[$cfg['skala']]) && is_numeric($row[$cfg['skala']])) {
                    $nrsScore = (int) $row[$cfg['skala']];
                    $obsNrs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'survey',
                        'Survey',
                        [['system' => 'http://snomed.info/sct', 'code' => '1172399009', 'display' => 'Numeric rating scale score']],
                        $iso,
                        ['valueInteger' => max(0, min(10, $nrsScore))]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|pain_nrs|{$t}", $obsNrs);
                }
            }
        }
    }

    private function collectFallRisk(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        // Adult Morse Fall Scale (LOINC 59461-4)
        $stM = $this->mysql->prepare("
            SELECT d.*, pg.no_ktp AS petugas_ktp
            FROM penilaian_lanjutan_resiko_jatuh_dewasa d
            LEFT JOIN pegawai pg ON pg.nik = d.nip
            WHERE d.no_rawat = ?
            ORDER BY d.tanggal DESC LIMIT 1
        ");
        $stM->execute([$noRawat]);
        if ($mRow = $stM->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($mRow['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $mRow['petugas_ktp'] ?? '', $idDokter);
            $score = (int) ($mRow['penilaian_jatuhmorse_totalnilai'] ?? 0);
            $obsMorse = PlaybookHelper::buildObservation(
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
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|morse", $obsMorse);

            $raMorse = $this->buildFallRiskAssessment($idPasien, $patientName, $perfId, $encRef, $iso, (string) ($mRow['hasil_skrining'] ?? ''), $score >= 45 ? 'high' : ($score >= 25 ? 'moderate' : 'low'));
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RiskAssessment', 'RiskAssessment', "{$noRawat}|ra_morse", $raMorse);
        }

        // Pediatric Humpty Dumpty Fall Scale (clinical-term OC000035)
        $stH = $this->mysql->prepare("
            SELECT a.*, pg.no_ktp AS petugas_ktp
            FROM penilaian_lanjutan_resiko_jatuh_anak a
            LEFT JOIN pegawai pg ON pg.nik = a.nip
            WHERE a.no_rawat = ?
            ORDER BY a.tanggal DESC LIMIT 1
        ");
        $stH->execute([$noRawat]);
        if ($hRow = $stH->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($hRow['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $hRow['petugas_ktp'] ?? '', $idDokter);
            $score = (int) ($hRow['penilaian_humptydumpty_totalnilai'] ?? 0);
            $obsHumpty = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000035', 'display' => 'Humpty Dumpty Scale']],
                $iso,
                ['valueQuantity' => ['value' => $score, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|humpty", $obsHumpty);

            $raHumpty = $this->buildFallRiskAssessment($idPasien, $patientName, $perfId, $encRef, $iso, (string) ($hRow['hasil_skrining'] ?? ''), $score >= 12 ? 'high' : 'low');
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'RiskAssessment', 'RiskAssessment', "{$noRawat}|ra_humpty", $raHumpty);
        }
    }

    private function buildFallRiskAssessment(
        string $idPasien,
        string $patientName,
        string $perfId,
        string $encRef,
        string $iso,
        string $hasilText,
        string $riskLevel
    ): array {
        $disp = match ($riskLevel) {
            'high'     => 'High likelihood',
            'moderate' => 'Moderate likelihood',
            default    => 'Low likelihood',
        };
        return [
            'resourceType'       => 'RiskAssessment',
            'status'             => 'final',
            'code'               => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '709510001', 'display' => 'Assessment of risk for disease']]],
            'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
            'encounter'          => ['reference' => $encRef],
            'occurrenceDateTime' => $iso,
            'performer'          => ['reference' => "Practitioner/{$perfId}"],
            'prediction'         => [[
                'outcome'         => ['text' => trim($hasilText) ?: 'Risiko Jatuh'],
                'qualitativeRisk' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/risk-probability', 'code' => $riskLevel, 'display' => $disp]]],
            ]],
        ];
    }

    private function buildFamilyMemberHistory(string $idPasien, string $patientName, string $iso, string $rpk): array
    {
        $lower = strtolower($rpk);
        $condCode = ['text' => $rpk];
        if (str_contains($lower, 'diabetes') || preg_match('/\bdm\b|kencing manis/i', $rpk)) {
            $condCode['coding'] = [[
                'system'  => 'http://snomed.info/sct',
                'code'    => '430679000',
                'display' => 'Family history of diabetes mellitus type 2',
            ]];
        } elseif (str_contains($lower, 'tremor')) {
            $condCode['coding'] = [[
                'system'  => 'http://snomed.info/sct',
                'code'    => '430726002',
                'display' => 'Family history of tremor',
            ]];
        }

        return [
            'resourceType'    => 'FamilyMemberHistory',
            'status'          => 'completed',
            'relationship'    => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-RoleCode', 'code' => 'FAMMEMB', 'display' => 'family member']]],
            'deceasedBoolean' => false,
            'patient'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
            'date'            => $iso,
            'condition'       => [[
                'code'               => $condCode,
                'contributedToDeath' => false,
                'onsetString'        => $rpk,
            ]],
        ];
    }
}
