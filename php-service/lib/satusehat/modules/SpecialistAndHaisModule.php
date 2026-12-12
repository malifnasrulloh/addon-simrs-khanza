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
            'OD' => ['726680007', 'Structure of right eye region', ['visuskanan', 'funduskanan', 'tiokanan', 'lensakanan']],
            'OS' => ['726675003', 'Structure of left eye region',  ['visuskiri', 'funduskiri', 'tiokiri', 'lensakiri']],
        ] as $side => [$bsCode, $bsDisp, $cols]) {
            $parts = [];
            foreach ($cols as $c) {
                if (($v = PlaybookHelper::cleanText($row[$c] ?? null)) !== null) {
                    $parts[] = "{$c}: {$v}";
                }
            }
            if ($parts === []) {
                continue;
            }
            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '10197-2', 'display' => 'Physical findings of Eye Narrative']],
                $iso,
                ['valueString' => implode(' | ', $parts)],
                null,
                [],
                [['system' => 'http://snomed.info/sct', 'code' => $bsCode, 'display' => $bsDisp]]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|mata|{$side}", $obs);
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
        $obs = PlaybookHelper::buildObservation(
            $idPasien,
            $patientName,
            $perfId,
            $encRef,
            'survey',
            'Survey',
            [['system' => 'http://snomed.info/sct', 'code' => '248279007', 'display' => 'Frailty index / phenotype']],
            $iso,
            ['valueQuantity' => ['value' => $score, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}'], 'note' => [['text' => "Frailty status: {$status}"]]]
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
        $iso = PlaybookHelper::toUtcIso(($row['tanggal'] ?? '') . ' 08:00:00', $visit['tgl_registrasi'] ?? null);
        $hasHais = ((int) ($row['VAP'] ?? 0) + (int) ($row['IAD'] ?? 0) + (int) ($row['PLEB'] ?? 0) + (int) ($row['ISK'] ?? 0) + (int) ($row['ILO'] ?? 0) + (int) ($row['HAP'] ?? 0)) > 0
            || strtoupper((string) ($row['DEKU'] ?? 'TIDAK')) === 'IYA';
        $summary = sprintf(
            'ETT=%d, CVL=%d, IVL=%d, UC=%d | VAP=%d, IAD=%d, PLEB=%d, ISK=%d, ILO=%d, HAP=%d, DEKU=%s',
            (int) ($row['ETT'] ?? 0), (int) ($row['CVL'] ?? 0), (int) ($row['IVL'] ?? 0), (int) ($row['UC'] ?? 0),
            (int) ($row['VAP'] ?? 0), (int) ($row['IAD'] ?? 0), (int) ($row['PLEB'] ?? 0), (int) ($row['ISK'] ?? 0),
            (int) ($row['ILO'] ?? 0), (int) ($row['HAP'] ?? 0), (string) ($row['DEKU'] ?? 'TIDAK')
        );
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
