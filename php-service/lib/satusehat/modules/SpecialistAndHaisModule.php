<?php

declare(strict_types=1);

/**
 * SpecialistAndHaisModule — 24. Gigi, 31. Mata, 42. Geriatri, 52. UPD Transfusion, HAIs/PPI.
 *
 * Maps `siknu` tables:
 *  - penilaian_medis_ralan_mata (654+ in 2026) -> Eye findings w/ right/left eye bodySite
 *  - penilaian_medis_ralan_bedah_mulut -> Odontogram & Oral exam
 *  - penilaian_awal_keperawatan_ralan_geriatri (288+ in 2026) -> Frailty Phenotype
 *  - monitoring_reaksi_tranfusi (90+ in 2026) -> Blood Transfusion Procedure + Observation
 *  - data_HAIs (2.7k+ in 2026) -> DeviceUseStatement (ETT/CVL/IVL/UC) & HAIs observation
 */
final class SpecialistAndHaisModule implements PlaybookModuleInterface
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
        return 'specialist_hais';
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

        $this->collectMata($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectBedahMulut($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectGeriatri($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectTransfusi($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectHais($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectMata(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        $st = $this->mysql->prepare("
            SELECT m.*, pg.no_ktp AS dokter_ktp
            FROM penilaian_medis_ralan_mata m
            LEFT JOIN pegawai pg ON pg.nik = m.kd_dokter
            WHERE m.no_rawat = ?
            ORDER BY m.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);

        foreach ([
            'OD' => ['726680007', 'Structure of right eye region', '79882-7', 'Visual acuity uncorrected Right eye by Snellen eye chart', '79892-6', 'Right eye Intraocular pressure', 'visuskanan', 'tiokanan', 'funduskanan', 'lensakanan'],
            'OS' => ['726675003', 'Structure of left eye region',  '79883-5', 'Visual acuity uncorrected Left eye by Snellen eye chart',  '79893-4', 'Left eye Intraocular pressure',  'visuskiri',  'tiokiri',  'funduskiri',  'lensakiri'],
        ] as $side => [$bsCode, $bsDisp, $visCode, $visDisp, $tioCode, $tioDisp, $visCol, $tioCol, $funCol, $lenCol]) {
            $bodySite = [['system' => 'http://snomed.info/sct', 'code' => $bsCode, 'display' => $bsDisp]];

            if (($vis = PlaybookHelper::cleanText($row[$visCol] ?? null)) !== null) {
                $valField = ['valueString' => $vis];
                if (preg_match('/^\s*(\d+(?:[.,]\d+)?)\s*\/\s*(\d+(?:[.,]\d+)?)\s*$/', $vis, $m)) {
                    $num = (float) str_replace(',', '.', $m[1]);
                    $den = (float) str_replace(',', '.', $m[2]);
                    if ($den > 0) {
                        $valField = [
                            'valueRatio' => [
                                'numerator'   => ['value' => $num, 'unit' => 'm', 'system' => 'http://unitsofmeasure.org', 'code' => 'm'],
                                'denominator' => ['value' => $den, 'unit' => 'm', 'system' => 'http://unitsofmeasure.org', 'code' => 'm'],
                            ],
                        ];
                    }
                }
                $obsVis = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://loinc.org', 'code' => $visCode, 'display' => $visDisp]],
                    $iso,
                    $valField,
                    null,
                    [],
                    $bodySite
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mata|visus|{$side}", $obsVis);
            }

            if (($tio = PlaybookHelper::cleanText($row[$tioCol] ?? null)) !== null) {
                $tioNum = is_numeric(str_replace(',', '.', $tio)) ? (float) str_replace(',', '.', $tio) : null;
                $tioVal = ($tioNum !== null && $tioNum > 0)
                    ? ['valueQuantity' => ['value' => $tioNum, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]
                    : ['valueString' => $tio];
                $obsTio = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://loinc.org', 'code' => $tioCode, 'display' => $tioDisp]],
                    $iso,
                    $tioVal,
                    null,
                    [],
                    $bodySite
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mata|tio|{$side}", $obsTio);
            }

            if (($fun = PlaybookHelper::cleanText($row[$funCol] ?? null)) !== null) {
                $obsFun = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://snomed.info/sct', 'code' => '43408002', 'display' => 'Fundus reflex']],
                    $iso,
                    ['valueString' => $fun],
                    null,
                    [],
                    $bodySite
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mata|fundus|{$side}", $obsFun);
            }

            if (($len = PlaybookHelper::cleanText($row[$lenCol] ?? null)) !== null) {
                $obsLen = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'exam',
                    'Exam',
                    [['system' => 'http://loinc.org', 'code' => '10197-2', 'display' => 'Physical findings of Eye Narrative']],
                    $iso,
                    ['valueString' => "Lensa {$side}: {$len}"],
                    null,
                    [],
                    $bodySite
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mata|{$side}", $obsLen);
            }
        }
    }

    private function collectBedahMulut(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        $st = $this->mysql->prepare("
            SELECT b.*, pg.no_ktp AS dokter_ktp
            FROM penilaian_medis_ralan_bedah_mulut b
            LEFT JOIN pegawai pg ON pg.nik = b.kd_dokter
            WHERE b.no_rawat = ?
            ORDER BY b.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $gigi = PlaybookHelper::cleanText($row['gigigeligi'] ?? null) ?? PlaybookHelper::cleanText($row['intra'] ?? null);
        if ($gigi === null) {
            return;
        }
        $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);
        $obs = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $perfId,
            $encRef,
            'exam',
            'Exam',
            [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000060', 'display' => 'Kondisi Gigi dan Mulut Lainnya']],
            $iso,
            ['valueString' => substr($gigi . (PlaybookHelper::cleanText($row['intra'] ?? null) ? " | Intraoral: {$row['intra']}" : ''), 0, 500)]
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|gigi", $obs);
    }

    private function collectGeriatri(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        $st = $this->mysql->prepare("
            SELECT g.*, pg.no_ktp AS petugas_ktp
            FROM penilaian_awal_keperawatan_ralan_geriatri g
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
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
        $score = (int) ($row['fraily_phenotype_nilai_total'] ?? 0);
        $status = PlaybookHelper::cleanText($row['fraily_phenotype_status'] ?? null) ?? 'Sehat';
        $extra = [
            'valueQuantity' => ['value' => $score, 'unit' => 'score', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'],
            'note'          => [['text' => "Frailty status: {$status}"]],
        ];
        if ($score >= 3 || stripos($status, 'rapuh') !== false) {
            $extra['interpretation'] = [[
                'coding' => [[
                    'system'  => 'http://terminology.kemkes.go.id',
                    'code'    => 'TK000238',
                    'display' => 'Sindroma Kerapuhan',
                ]],
            ]];
        }
        $obs = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $perfId,
            $encRef,
            'survey',
            'Survey',
            [['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000235', 'display' => 'Total Skor Skrining Kerentanan (RAPUH)']],
            $iso,
            $extra
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|geriatri_frailty", $obs);
    }

    private function collectTransfusi(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        $st = $this->mysql->prepare("
            SELECT t.*, pg.no_ktp AS petugas_ktp
            FROM monitoring_reaksi_tranfusi t
            LEFT JOIN pegawai pg ON pg.nik = t.nip
            WHERE t.no_rawat = ?
            ORDER BY t.tgl_perawatan ASC, t.jam_rawat ASC LIMIT 5
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $dtStr = trim(($row['tgl_perawatan'] ?? '') . ' ' . ($row['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $proc = [
                'resourceType'    => 'Procedure',
                'status'          => 'completed',
                'category'        => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '277132007', 'display' => 'Therapeutic procedure']]],
                'code'            => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '5447007', 'display' => 'Transfusion of blood']], 'text' => 'Transfusi ' . ($row['produk_darah'] ?? 'Darah') . ' No.Kantong: ' . ($row['no_kantong'] ?? '-')],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $iso, 'end' => $iso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|transfusi|{$idx}", $proc);
        }
    }

    private function collectHais(string $noRawat, array $visit, string $idPasien, string $patientName, string $idDokter, string $encRef, callable $routeItem): void
    {
        $st = $this->mysql->prepare("SELECT * FROM data_HAIs WHERE no_rawat = ? AND tanggal != '0004-07-01' ORDER BY tanggal DESC LIMIT 1");
        $st->execute([$noRawat]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }
        $rawTgl = trim((string) ($row['tanggal'] ?? ''));
        $year = (int) substr($rawTgl, 0, 4);
        $maxYear = (int) gmdate('Y') + 1;
        $safeDate = ($year >= 2015 && $year <= $maxYear) ? "{$rawTgl} 08:00:00" : null;
        $iso = PlaybookHelper::toUtcIso($safeDate, $visit['tgl_registrasi'] ?? null);
        $isDeku = strtoupper((string) ($row['DEKU'] ?? 'TIDAK')) === 'IYA';
        $hasHais = ((int) ($row['VAP'] ?? 0) + (int) ($row['IAD'] ?? 0) + (int) ($row['PLEB'] ?? 0) + (int) ($row['ISK'] ?? 0) + (int) ($row['ILO'] ?? 0) + (int) ($row['HAP'] ?? 0)) > 0
            || $isDeku;
        $summary = sprintf(
            'ETT=%d, CVL=%d, IVL=%d, UC=%d | VAP=%d, IAD=%d, PLEB=%d, ISK=%d, ILO=%d, HAP=%d, DEKU=%s',
            (int) ($row['ETT'] ?? 0), (int) ($row['CVL'] ?? 0), (int) ($row['IVL'] ?? 0), (int) ($row['UC'] ?? 0),
            (int) ($row['VAP'] ?? 0), (int) ($row['IAD'] ?? 0), (int) ($row['PLEB'] ?? 0), (int) ($row['ISK'] ?? 0),
            (int) ($row['ILO'] ?? 0), (int) ($row['HAP'] ?? 0), (string) ($row['DEKU'] ?? 'TIDAK')
        );
        // Official Postman 03. IGD / 21. Jantung / 26. Klaim code 285304000 for pressure injury (DEKU)
        $obsDeku = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $idDokter,
            $encRef,
            'exam',
            'Exam',
            [['system' => 'http://snomed.info/sct', 'code' => '285304000', 'display' => 'At risk of pressure injury']],
            $iso,
            ['valueBoolean' => $isDeku]
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|hais_deku", $obsDeku);

        $obs = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $idDokter,
            $encRef,
            'survey',
            'Survey',
            [['system' => 'http://snomed.info/sct', 'code' => '409680005', 'display' => 'Healthcare-associated infection surveillance']],
            $iso,
            ['valueBoolean' => $hasHais, 'note' => [['text' => $summary]]]
        );
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|hais", $obs);
    }
}
