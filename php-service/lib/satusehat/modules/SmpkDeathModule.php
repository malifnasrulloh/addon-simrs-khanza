<?php

declare(strict_types=1);

/**
 * SmpkDeathModule — 48. Use Case Sertifikat Medis Penyebab Kematian (SMPK).
 *
 * Maps `siknu.pasien_mati` + `pasien` (tgl_lahir) + `visit`:
 *  - Observation Age at death (loinc.org|39016-1)
 *  - Observation Cause of death lines a..d (loinc.org|79378-6) from icd1..icd4
 *  - Composition Death certificate (loinc.org|64297-5)
 */
final class SmpkDeathModule implements PlaybookModuleInterface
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
        return 'smpk_death';
    }

    public function collect(
        array $visit,
        string $idPasien,
        string $idDokter,
        array $existingParentIds,
        callable $routeItem
    ): void {
        if (empty($visit['is_dead']) && empty($visit['mati_tanggal'])) {
            return;
        }
        $noRawat = (string) ($visit['no_rawat'] ?? '');
        $noRm = (string) ($visit['no_rkm_medis'] ?? '');
        if ($noRawat === '' || $noRm === '') {
            return;
        }
        $encRef = PlaybookHelper::encounterRef($existingParentIds['Encounter'] ?? null);
        $patientName = (string) ($visit['nm_pasien'] ?? '');

        $st = $this->mysql->prepare("
            SELECT pm.*, p.tgl_lahir, pg.no_ktp AS dokter_ktp
            FROM pasien_mati pm
            INNER JOIN pasien p ON p.no_rkm_medis = pm.no_rkm_medis
            LEFT JOIN pegawai pg ON pg.nik = pm.kd_dokter
            WHERE pm.no_rkm_medis = ?
            ORDER BY pm.tanggal DESC
            LIMIT 1
        ");
        $st->execute([$noRm]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $deathDt = trim(($row['tanggal'] ?? '') . ' ' . ($row['jam'] ?? '00:00:00'));
        $iso = PlaybookHelper::toUtcIso($deathDt, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);

        $sectionEntries = [];

        // 1. Age at death (LOINC 39016-1)
        if (!empty($row['tgl_lahir']) && !empty($row['tanggal'])) {
            $b = strtotime($row['tgl_lahir']);
            $d = strtotime($row['tanggal']);
            if ($b !== false && $d !== false && $d >= $b) {
                $years = (int) floor(($d - $b) / (365.25 * 86400));
                $lkAge = "{$noRawat}|smpk_age";
                $obsAge = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'survey',
                    'Survey',
                    [['system' => 'http://loinc.org', 'code' => '39016-1', 'display' => 'Age at death']],
                    $iso,
                    ['valueQuantity' => ['value' => max(0, $years), 'unit' => 'year', 'system' => 'http://unitsofmeasure.org', 'code' => 'a']]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', $lkAge, $obsAge);
                $exId = $this->stateStore->getModuleResourceId($this->moduleKey(), $lkAge);
                $sectionEntries['info'][] = ['reference' => $exId ? "Observation/{$exId}" : "Observation/ref:{$lkAge}"];
            }
        }

        // 2. Cause of death lines 1..4 (LOINC 79378-6; 48. SMPK uses valueInteger 1..4)
        foreach (['icd1' => ['a', 1], 'icd2' => ['b', 2], 'icd3' => ['c', 3], 'icd4' => ['d', 4]] as $col => [$lineLetter, $lineNum]) {
            $val = PlaybookHelper::cleanText($row[$col] ?? null);
            if ($val === null) {
                continue;
            }
            $lkCause = "{$noRawat}|smpk_cause|{$lineLetter}";
            $obsCause = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://loinc.org', 'code' => '79378-6', 'display' => 'Cause of death']],
                $iso,
                ['valueString' => $val],
                null,
                [[
                    'code'         => ['coding' => [['system' => 'http://terminology.kemkes.go.id', 'code' => 'line-number', 'display' => 'Line Number']]],
                    'valueInteger' => $lineNum,
                ]]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', $lkCause, $obsCause);
            $exId = $this->stateStore->getModuleResourceId($this->moduleKey(), $lkCause);
            $sectionEntries['causes'][] = ['reference' => $exId ? "Observation/{$exId}" : "Observation/ref:{$lkCause}"];
        }

        // 3. Composition Death Certificate (LOINC 64297-5)
        if ($sectionEntries !== []) {
            $sections = [];
            if (!empty($sectionEntries['info'])) {
                $sections[] = [
                    'title' => 'Data Informasi Kematian',
                    'code'  => ['coding' => [['system' => 'http://terminology.kemkes.go.id', 'code' => 'TK000258', 'display' => 'Data Informasi Kematian']]],
                    'entry' => $sectionEntries['info'],
                ];
            }
            if (!empty($sectionEntries['causes'])) {
                $sections[] = [
                    'title' => 'Data Medis Penyebab Kematian',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '79378-6', 'display' => 'Cause of death']]],
                    'entry' => $sectionEntries['causes'],
                ];
            }
            $comp = [
                'resourceType' => 'Composition',
                'identifier'   => [
                    'system' => "http://sys-ids.kemkes.go.id/composition/{$this->config->orgId}",
                    'value'  => "{$noRawat}|smpk",
                ],
                'status'       => 'final',
                'type'         => ['coding' => [['system' => 'http://loinc.org', 'code' => '64297-5', 'display' => 'Death certificate']]],
                'title'        => 'Sertifikat Medis Penyebab Kematian (SMPK) - ' . $patientName,
                'date'         => $iso,
                'subject'      => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'    => ['reference' => $encRef],
                'author'       => [['reference' => "Practitioner/{$perfId}"]],
                'attester'     => [['mode' => 'legal', 'time' => $iso, 'party' => ['reference' => "Practitioner/{$perfId}"]]],
                'section'      => $sections,
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Composition', 'Composition', "{$noRawat}|smpk_comp", $comp);
        }
    }
}
