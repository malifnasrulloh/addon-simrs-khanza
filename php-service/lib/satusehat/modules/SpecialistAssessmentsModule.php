<?php

declare(strict_types=1);

/**
 * SpecialistAssessmentsModule — Wave 5 Parameterized Specialist & Profession Assessments.
 *
 * Covers 10 populated `siknu` tables using Postman-verified LOINC/SNOMED/Kemkes codes:
 *  - penilaian_medis_ralan_kandungan, penilaian_medis_ranap_kandungan
 *  - penilaian_bayi_baru_lahir
 *  - penilaian_medis_ralan_bedah, penilaian_medis_ralan_penyakit_dalam,
 *    penilaian_medis_ralan_anak, penilaian_medis_ralan_neurologi, penilaian_medis_ralan_jantung
 *  - penilaian_fisioterapi, penilaian_awal_keperawatan_gigi
 */
final class SpecialistAssessmentsModule implements PlaybookModuleInterface
{
    private \PDO $mysql;
    private \SatuSehatDatabase $db;
    private \OrchestratorStateStore $stateStore;

    /**
     * Declarative table specs for uniform medical/specialist tables.
     *
     * @var array<string, array<string, mixed>>
     */
    private const ASSESSMENT_SPECS = [
        'kandungan_ralan' => [
            'table'       => 'penilaian_medis_ralan_kandungan',
            'prac_col'    => 'kd_dokter',
            'rpk_col'     => 'rpk',
            'kes_col'     => 'kesadaran',
            'gcs_col'     => 'gcs',
            'obs_numeric' => [
                'tfu' => ['11881-0', 'Uterus Fundal height Tape measure', 'cm', 'cm', 5.0, 60.0],
                'djj' => ['55283-6', 'Fetal Heart rate', 'beats/minute', '{beats}/min', 60.0, 220.0],
                'tbj' => ['89087-1', 'Fetal Body weight Estimated', 'g', 'g', 200.0, 6500.0],
            ],
            'exam_cols'   => [
                'kepala' => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
                'mata'   => ['http://loinc.org', '10197-2', 'Physical findings of Eye Narrative'],
                'tht'    => ['http://loinc.org', '10195-6', 'Physical findings of Ear Narrative'],
            ],
        ],
        'kandungan_ranap' => [
            'table'       => 'penilaian_medis_ranap_kandungan',
            'prac_col'    => 'kd_dokter',
            'rpk_col'     => 'rpk',
            'kes_col'     => 'kesadaran',
            'gcs_col'     => 'gcs',
            'obs_numeric' => [
                'tfu' => ['11881-0', 'Uterus Fundal height Tape measure', 'cm', 'cm', 5.0, 60.0],
                'djj' => ['55283-6', 'Fetal Heart rate', 'beats/minute', '{beats}/min', 60.0, 220.0],
                'tbj' => ['89087-1', 'Fetal Body weight Estimated', 'g', 'g', 200.0, 6500.0],
            ],
            'exam_cols'   => [
                'kepala' => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
                'mata'   => ['http://loinc.org', '10197-2', 'Physical findings of Eye Narrative'],
                'tht'    => ['http://loinc.org', '10195-6', 'Physical findings of Ear Narrative'],
            ],
        ],
        'bedah' => [
            'table'     => 'penilaian_medis_ralan_bedah',
            'prac_col'  => 'kd_dokter',
            'kes_col'   => 'kesadaran',
            'gcs_col'   => 'gcs',
            'pain_col'  => 'nyeri',
            'exam_cols' => [
                'kepala'      => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
                'ket_lokalis' => ['http://loinc.org', '51848-0', 'Assessments'],
            ],
        ],
        'penyakit_dalam' => [
            'table'     => 'penilaian_medis_ralan_penyakit_dalam',
            'prac_col'  => 'kd_dokter',
            'kes_col'   => 'kesadaran',
            'gcs_col'   => 'gcs',
            'pain_col'  => 'nyeri',
            'exam_cols' => [
                'keterangan_kepala' => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
            ],
        ],
        'anak' => [
            'table'     => 'penilaian_medis_ralan_anak',
            'prac_col'  => 'kd_dokter',
            'rpk_col'   => 'rpk',
            'kes_col'   => 'kesadaran',
            'gcs_col'   => 'gcs',
            'exam_cols' => [
                'kepala' => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
                'mata'   => ['http://loinc.org', '10197-2', 'Physical findings of Eye Narrative'],
                'tht'    => ['http://loinc.org', '10195-6', 'Physical findings of Ear Narrative'],
            ],
        ],
        'neurologi' => [
            'table'     => 'penilaian_medis_ralan_neurologi',
            'prac_col'  => 'kd_dokter',
            'kes_col'   => 'kesadaran',
            'gcs_col'   => 'gcs',
            'pain_col'  => 'nyeri',
            'exam_cols' => [
                'keterangan_kepala' => ['http://loinc.org', '10199-8', 'Physical findings of Head Narrative'],
            ],
        ],
        'jantung' => [
            'table'     => 'penilaian_medis_ralan_jantung',
            'prac_col'  => 'kd_dokter',
            'rpk_col'   => 'rpk',
            'pain_col'  => 'nyeri',
            'exam_cols' => [
                'ekg' => ['http://loinc.org', '51848-0', 'Assessments'],
            ],
        ],
    ];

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
        return 'specialist_assessments';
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

        $this->collectConfiguredSpecialists($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectBayiBaruLahir($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectFisioterapi($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectKeperawatanGigi($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectConfiguredSpecialists(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $kesMap = [
            'Compos Mentis' => ['248234008', 'Mentally alert'],
            'Apatis'        => ['20602000',  'Apathy'],
            'Somnolen'      => ['271782001', 'Drowsy'],
            'Sopor'         => ['422768004', 'Unresponsive'],
            'Koma'          => ['371632003', 'Comatose'],
        ];

        foreach (self::ASSESSMENT_SPECS as $specKey => $spec) {
            $tbl = $spec['table'];
            $pracCol = $spec['prac_col'];
            $st = $this->mysql->prepare("
                SELECT m.*, pg.no_ktp AS prac_ktp
                FROM {$tbl} m
                LEFT JOIN pegawai pg ON pg.nik = m.{$pracCol}
                WHERE m.no_rawat = ?
                ORDER BY m.tanggal DESC LIMIT 1
            ");
            $st->execute([$noRawat]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (!$row) {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['prac_ktp'] ?? '', $idDokter);

            if (!empty($spec['rpk_col'])) {
                $rpk = PlaybookHelper::hasMeaningfulClinicalText($row[$spec['rpk_col']] ?? null);
                if ($rpk !== null) {
                    $fmh = PlaybookHelper::buildFamilyMemberHistory($idPasien, $patientName, $iso, $rpk);
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'FamilyMemberHistory', 'FamilyMemberHistory', "{$noRawat}|spec|{$specKey}|fmh", $fmh);
                }
            }

            if (!empty($spec['kes_col'])) {
                $kesRaw = trim((string) ($row[$spec['kes_col']] ?? ''));
                if (isset($kesMap[$kesRaw])) {
                    [$kCode, $kDisp] = $kesMap[$kesRaw];
                    $obsKes = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'exam',
                        'Exam',
                        [['system' => 'http://loinc.org', 'code' => '67775-7', 'display' => 'Level of responsiveness']],
                        $iso,
                        ['valueCodeableConcept' => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => $kCode, 'display' => $kDisp]]]]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|{$specKey}|kes", $obsKes);
                }
            }

            if (!empty($spec['gcs_col'])) {
                $gcs = PlaybookHelper::parsePositiveFloat($row[$spec['gcs_col']] ?? null, 3.0, 15.0);
                if ($gcs !== null) {
                    $obsGcs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'exam',
                        'Exam',
                        [['system' => 'http://loinc.org', 'code' => '9269-2', 'display' => 'Glasgow coma score total']],
                        $iso,
                        ['valueQuantity' => ['value' => (int) round($gcs), 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|{$specKey}|gcs", $obsGcs);
                }
            }

            if (!empty($spec['pain_col'])) {
                $painText = PlaybookHelper::hasMeaningfulClinicalText($row[$spec['pain_col']] ?? null);
                if ($painText !== null) {
                    $obsPain = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'exam',
                        'Exam',
                        [['system' => 'http://snomed.info/sct', 'code' => '22253000', 'display' => 'Pain']],
                        $iso,
                        ['valueString' => substr($painText, 0, 250)]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|{$specKey}|pain", $obsPain);
                }
            }

            foreach ($spec['obs_numeric'] ?? [] as $col => [$code, $disp, $unit, $ucum, $min, $max]) {
                $v = PlaybookHelper::parsePositiveFloat($row[$col] ?? null, $min, $max);
                if ($v !== null) {
                    $obsNum = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'exam',
                        'Exam',
                        [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                        $iso,
                        ['valueQuantity' => ['value' => $v, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $ucum]]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|{$specKey}|{$col}", $obsNum);
                }
            }

            foreach ($spec['exam_cols'] ?? [] as $col => [$sys, $code, $disp]) {
                $txt = PlaybookHelper::hasMeaningfulClinicalText($row[$col] ?? null);
                if ($txt !== null && !in_array(strtolower($txt), ['tidak diperiksa', 'tidak ada kelainan'], true)) {
                    $obsEx = PlaybookHelper::buildObservation(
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
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|{$specKey}|{$col}", $obsEx);
                }
            }
        }
    }

    private function collectBayiBaruLahir(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT b.*, pg.no_ktp AS dokter_ktp
            FROM penilaian_bayi_baru_lahir b
            LEFT JOIN pegawai pg ON pg.nik = b.kd_dokter
            WHERE b.no_rawat = ?
            ORDER BY b.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);

        foreach ([
            'n1'  => ['9272-6', '1 minute Apgar Score'],
            'n5'  => ['9274-2', '5 minute Apgar Score'],
            'n10' => ['9271-8', '10 minute Apgar Score'],
        ] as $col => [$code, $disp]) {
            $val = PlaybookHelper::parseFloat($row[$col] ?? null);
            if ($val !== null && $val >= 0 && $val <= 10) {
                $obs = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'survey',
                    'Survey',
                    [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                    $iso,
                    ['valueQuantity' => ['value' => (int) round($val), 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bbl|{$col}", $obs);
            }
        }

        if (($bb = PlaybookHelper::parsePositiveFloat($row['bblahir'] ?? null, 0.2, 8000.0)) !== null) {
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
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bbl|bb", $obsBb);
        }

        foreach ([
            'panjang_badan'  => ['89269-5', 'Body height Measured --at birth', 20.0, 80.0],
            'lingkar_kepala' => ['9843-4', 'Head Occipital-frontal circumference', 15.0, 60.0],
        ] as $col => [$code, $disp, $min, $max]) {
            if (($v = PlaybookHelper::parsePositiveFloat($row[$col] ?? null, $min, $max)) !== null) {
                $obs = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://loinc.org', 'code' => $code, 'display' => $disp]],
                    $iso,
                    ['valueQuantity' => ['value' => $v, 'unit' => 'cm', 'system' => 'http://unitsofmeasure.org', 'code' => 'cm']]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bbl|{$col}", $obs);
            }
        }

        if (($deliv = PlaybookHelper::cleanText($row['cara_persalinan'] ?? $row['macam_persalinan'] ?? null)) !== null) {
            $obsDel = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '57071-3', 'display' => 'Obstetric delivery method']],
                $iso,
                ['valueString' => $deliv]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|bbl|delivery", $obsDel);
        }

        $resus = PlaybookHelper::hasMeaningfulClinicalText($row['resusitasi_saat_lahir'] ?? null);
        if ($resus !== null && stripos($resus, 'ya') !== false) {
            $proc = [
                'resourceType'    => 'Procedure',
                'status'          => 'completed',
                'category'        => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '277132007', 'display' => 'Therapeutic procedure']]],
                'code'            => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '386412000', 'display' => 'Resuscitation of neonate']], 'text' => PlaybookHelper::cleanText($row['keterangan_resusitasi_saat_lahir'] ?? null) ?? 'Resusitasi Neonatus'],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $iso, 'end' => $iso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|bbl|resusitasi", $proc);
        }
    }

    private function collectFisioterapi(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT f.tanggal, f.adl, f.kekuatan_otot, f.diagnosis_fisio, f.rencana_terapi, pg.no_ktp AS prac_ktp
            FROM penilaian_fisioterapi f
            LEFT JOIN pegawai pg ON pg.nik = f.nip
            WHERE f.no_rawat = ?
            ORDER BY f.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $summary = implode(' | ', array_filter([
            PlaybookHelper::cleanText($row['diagnosis_fisio'] ?? null) ? "Dx Fisio: {$row['diagnosis_fisio']}" : null,
            PlaybookHelper::cleanText($row['adl'] ?? null) ? "ADL: {$row['adl']}" : null,
            PlaybookHelper::cleanText($row['kekuatan_otot'] ?? null) ? "Kekuatan Otot: {$row['kekuatan_otot']}" : null,
            PlaybookHelper::cleanText($row['rencana_terapi'] ?? null) ? "Terapi: {$row['rencana_terapi']}" : null,
        ]));
        if ($summary === '') {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['prac_ktp'] ?? '', $idDokter);
        $obs = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $perfId,
            $encRef,
            'exam',
            'Exam',
            [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Assessments']],
            $iso,
            ['valueString' => substr($summary, 0, 500)]
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|fisio", $obs);
    }

    private function collectKeperawatanGigi(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT g.tanggal, g.kebersihan_mulut, g.mukosa_mulut, g.karies, g.karang_gigi, g.gingiva, g.palatum, pg.no_ktp AS prac_ktp
            FROM penilaian_awal_keperawatan_gigi g
            LEFT JOIN pegawai pg ON pg.nik = g.nip
            WHERE g.no_rawat = ?
            ORDER BY g.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['prac_ktp'] ?? '', $idDokter);

        $oralParts = array_filter([
            PlaybookHelper::cleanText($row['kebersihan_mulut'] ?? null) ? "Kebersihan: {$row['kebersihan_mulut']}" : null,
            PlaybookHelper::cleanText($row['mukosa_mulut'] ?? null) ? "Mukosa: {$row['mukosa_mulut']}" : null,
            PlaybookHelper::cleanText($row['karies'] ?? null) ? "Karies: {$row['karies']}" : null,
            PlaybookHelper::cleanText($row['karang_gigi'] ?? null) ? "Karang gigi: {$row['karang_gigi']}" : null,
            PlaybookHelper::cleanText($row['gingiva'] ?? null) ? "Gingiva: {$row['gingiva']}" : null,
        ]);
        if ($oralParts !== []) {
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000060', 'display' => 'Kondisi Gigi dan Mulut Lainnya']],
                $iso,
                ['valueString' => substr(implode(' | ', $oralParts), 0, 500)]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|kep_gigi", $obs);
        }

        if (($pal = PlaybookHelper::hasMeaningfulClinicalText($row['palatum'] ?? null)) !== null) {
            $obsPal = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '32460-8', 'display' => 'Physical findings of Palate']],
                $iso,
                ['valueString' => substr($pal, 0, 250)]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|spec|kep_gigi_palatum", $obsPal);
        }
    }
}
