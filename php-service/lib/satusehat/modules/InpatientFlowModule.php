<?php

declare(strict_types=1);

/**
 * InpatientFlowModule — Kategori C Rawat Inap Transfer, Pemulangan & Checklist Ruang Intensif.
 *
 * Covers:
 *  - `transfer_pasien_antar_ruang` (24k+ rows) -> Pre/Post vital Observation + Transfer Composition
 *  - `perencanaan_pemulangan` (2.5k+ rows) -> Discharge CarePlan
 *  - `checklist_kriteria_{masuk,keluar}_{icu,hcu,nicu,picu}` (1.6k+ rows) -> Eligibility Observation
 */
final class InpatientFlowModule implements PlaybookModuleInterface
{
    private \PDO $mysql;
    private \SatuSehatDatabase $db;
    private \OrchestratorStateStore $stateStore;
    private string $orgId;

    public function __construct(
        \PDO $mysql,
        \SatuSehatDatabase $db,
        \OrchestratorStateStore $stateStore,
        string $orgId = ''
    ) {
        $this->mysql = $mysql;
        $this->db = $db;
        $this->stateStore = $stateStore;
        $this->orgId = $orgId;
    }

    public function moduleKey(): string
    {
        return 'inpatient_flow';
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

        $this->collectTransferAntarRuang($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectDischargePlanning($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectIntensiveChecklists($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectTransferAntarRuang(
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
                SELECT t.*, pg1.no_ktp AS serah_ktp, pg2.no_ktp AS terima_ktp
                FROM transfer_pasien_antar_ruang t
                LEFT JOIN pegawai pg1 ON pg1.nik = t.nip_menyerahkan
                LEFT JOIN pegawai pg2 ON pg2.nik = t.nip_menerima
                WHERE t.no_rawat = ?
                ORDER BY t.tanggal_masuk ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        $vitalDefs = [
            'nadi' => ['8867-4', 'Heart rate', 'beats/minute', '/min', 20.0, 260.0],
            'rr'   => ['9279-1', 'Respiratory rate', 'breaths/minute', '/min', 5.0, 100.0],
            'suhu' => ['8310-5', 'Body temperature', 'Cel', 'Cel', 30.0, 44.0],
        ];

        foreach ($rows as $row) {
            $dtKey = trim((string) ($row['tanggal_masuk'] ?? ''));
            $isoPre = PlaybookHelper::toUtcIso($dtKey !== '' ? $dtKey : ($row['tanggal_pindah'] ?? null), $visit['tgl_registrasi'] ?? null);
            $isoPost = PlaybookHelper::toUtcIso($row['tanggal_pindah'] ?? $dtKey, $visit['tgl_registrasi'] ?? null);
            // SATUSEHAT deduplicates Observation by (subject, encounter, code, effectiveDateTime).
            // Ensure pre-transfer and post-transfer vitals never share an identical effectiveDateTime.
            if ($isoPost === $isoPre) {
                try {
                    $isoPost = (new \DateTimeImmutable($isoPre))->modify('+60 seconds')->format('Y-m-d\TH:i:s\+00:00');
                } catch (\Throwable $e) {
                    // keep fallback
                }
            }
            $iso = $isoPost;
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['serah_ktp'] ?? ($row['terima_ktp'] ?? ''), $idDokter);

            foreach (['pre' => 'sebelum_transfer', 'post' => 'sesudah_transfer'] as $phase => $suffix) {
                $phaseIso = $phase === 'pre' ? $isoPre : $isoPost;
                foreach ($vitalDefs as $metric => [$loincCode, $loincDisp, $unit, $ucum, $min, $max]) {
                    $col = "{$metric}_{$suffix}";
                    $val = PlaybookHelper::parsePositiveFloat($row[$col] ?? null, $min, $max);
                    if ($val === null) {
                        continue;
                    }
                    $obs = PlaybookHelper::buildObservation(
                        $idPasien,
                        $patientName,
                        $perfId,
                        $encRef,
                        'vital-signs',
                        'Vital Signs',
                        [['system' => 'http://loinc.org', 'code' => $loincCode, 'display' => $loincDisp]],
                        $phaseIso,
                        ['valueQuantity' => ['value' => $val, 'unit' => $unit, 'system' => 'http://unitsofmeasure.org', 'code' => $ucum]]
                    );
                    PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|transfer_obs|{$dtKey}|{$metric}_{$phase}", $obs);
                }

                $tdRaw = trim((string) ($row["td_{$suffix}"] ?? ''));
                if (preg_match('/^(\d{2,3})\s*\/\s*(\d{2,3})$/', $tdRaw, $m)) {
                    $sys = PlaybookHelper::parsePositiveFloat($m[1], 40.0, 300.0);
                    $dia = PlaybookHelper::parsePositiveFloat($m[2], 20.0, 200.0);
                    if ($sys !== null) {
                        $obsSys = PlaybookHelper::buildObservation(
                            $idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs',
                            [['system' => 'http://loinc.org', 'code' => '8480-6', 'display' => 'Systolic blood pressure']],
                            $phaseIso, ['valueQuantity' => ['value' => $sys, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]
                        );
                        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|transfer_obs|{$dtKey}|td_sys_{$phase}", $obsSys);
                    }
                    if ($dia !== null) {
                        $obsDia = PlaybookHelper::buildObservation(
                            $idPasien, $patientName, $perfId, $encRef, 'vital-signs', 'Vital Signs',
                            [['system' => 'http://loinc.org', 'code' => '8462-4', 'display' => 'Diastolic blood pressure']],
                            $phaseIso, ['valueQuantity' => ['value' => $dia, 'unit' => 'mmHg', 'system' => 'http://unitsofmeasure.org', 'code' => 'mm[Hg]']]
                        );
                        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|transfer_obs|{$dtKey}|td_dia_{$phase}", $obsDia);
                    }
                }
            }

            $summaryParts = array_filter([
                ($ar = PlaybookHelper::cleanText($row['asal_ruang'] ?? null)) ? "Asal: {$ar}" : null,
                ($rs = PlaybookHelper::cleanText($row['ruang_selanjutnya'] ?? null)) ? "Tujuan: {$rs}" : null,
                ($ind = PlaybookHelper::cleanText($row['indikasi_pindah_ruang'] ?? null)) ? "Indikasi: {$ind}" : null,
                ($met = PlaybookHelper::cleanText($row['metode_pemindahan_pasien'] ?? null)) ? "Metode: {$met}" : null,
                ($alat = PlaybookHelper::cleanText($row['peralatan_yang_menyertai'] ?? null)) ? "Peralatan: {$alat}" : null,
                ($ku = PlaybookHelper::cleanText($row['keadaan_umum_sesudah_transfer'] ?? null)) ? "KU Post-Transfer: {$ku}" : null,
            ]);
            if ($summaryParts === []) {
                continue;
            }
            $comp = [
                'resourceType' => 'Composition',
                'identifier'   => [
                    'system' => "http://sys-ids.kemkes.go.id/composition/{$this->orgId}",
                    'value'  => "{$noRawat}|transfer|{$dtKey}",
                ],
                'status'    => 'final',
                'type'      => ['coding' => [['system' => 'http://loinc.org', 'code' => '18761-7', 'display' => 'Transfer summary note']]],
                'title'     => 'Ringkasan Transfer Pasien Antar Ruang - ' . $noRawat,
                'date'      => $iso,
                'subject'   => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter' => ['reference' => $encRef],
                'author'    => [['reference' => "Practitioner/{$perfId}"]],
                'custodian' => ['reference' => "Organization/{$this->orgId}"],
                'section'   => [[
                    'title' => 'Transfer Pasien Antar Ruang',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '18761-7', 'display' => 'Transfer summary note']]],
                    'text'  => PlaybookHelper::xhtmlDiv(implode(' | ', $summaryParts)),
                ]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Composition', 'Composition', "{$noRawat}|transfer_comp|{$dtKey}", $comp);
        }
    }

    private function collectDischargePlanning(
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
                FROM perencanaan_pemulangan p
                LEFT JOIN pegawai pg ON pg.nik = p.nip
                WHERE p.no_rawat = ?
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

        $parts = array_filter([
            ($rp = PlaybookHelper::cleanText($row['rencana_pulang'] ?? null)) ? "Rencana Pulang: {$rp}" : null,
            ($am = PlaybookHelper::cleanText($row['alasan_masuk'] ?? null)) ? "Alasan Masuk: {$am}" : null,
            ($dm = PlaybookHelper::cleanText($row['diagnosa_medis'] ?? null)) ? "Diagnosa: {$dm}" : null,
            ($bp = PlaybookHelper::cleanText($row['bantuan_diperlukan_dalam'] ?? null)) ? "Kebutuhan Bantuan: {$bp}" : null,
            ($ts = PlaybookHelper::cleanText($row['pasien_tinggal_sendiri'] ?? null)) ? "Tinggal Sendiri: {$ts}" : null,
        ]);
        if ($parts === []) {
            return;
        }

        $iso = PlaybookHelper::toUtcIso($row['rencana_pulang'] ?? null, $visit['tgl_registrasi'] ?? null);
        $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
        $cp = [
            'resourceType' => 'CarePlan',
            'status'       => 'active',
            'intent'       => 'plan',
            'category'     => [[
                'coding' => [[
                    'system'  => 'http://snomed.info/sct',
                    'code'    => '736285004',
                    'display' => 'Discharge care plan',
                ]],
            ]],
            'title'       => 'Perencanaan Pemulangan Pasien',
            'description' => substr(implode(' | ', $parts), 0, 500),
            'subject'     => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
            'encounter'   => ['reference' => $encRef],
            'created'     => $iso,
            'author'      => ['reference' => "Practitioner/{$perfId}"],
        ];
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'CarePlan', 'CarePlan', "{$noRawat}|discharge_plan", $cp);
    }

    private function collectIntensiveChecklists(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $tables = [
            ['checklist_kriteria_masuk_icu',  'chk_masuk_icu',  'Checklist Kriteria Masuk ICU'],
            ['checklist_kriteria_keluar_icu', 'chk_keluar_icu', 'Checklist Kriteria Keluar ICU'],
            ['checklist_kriteria_masuk_hcu',  'chk_masuk_hcu',  'Checklist Kriteria Masuk HCU'],
            ['checklist_kriteria_keluar_hcu', 'chk_keluar_hcu', 'Checklist Kriteria Keluar HCU'],
            ['checklist_kriteria_masuk_nicu', 'chk_masuk_nicu', 'Checklist Kriteria Masuk NICU'],
            ['checklist_kriteria_keluar_nicu','chk_keluar_nicu','Checklist Kriteria Keluar NICU'],
            ['checklist_kriteria_masuk_picu', 'chk_masuk_picu', 'Checklist Kriteria Masuk PICU'],
            ['checklist_kriteria_keluar_picu','chk_keluar_picu','Checklist Kriteria Keluar PICU'],
        ];

        foreach ($tables as [$table, $shortKey, $label]) {
            try {
                $st = $this->mysql->prepare("
                    SELECT c.*, pg.no_ktp AS petugas_ktp
                    FROM {$table} c
                    LEFT JOIN pegawai pg ON pg.nik = c.nik
                    WHERE c.no_rawat = ?
                    ORDER BY c.tanggal ASC
                ");
                $st->execute([$noRawat]);
                $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
            } catch (\Throwable $e) {
                continue;
            }

            foreach ($rows as $row) {
                $dt = trim((string) ($row['tanggal'] ?? ''));
                $met = [];
                foreach ($row as $col => $val) {
                    if (in_array($col, ['no_rawat', 'tanggal', 'nik', 'petugas_ktp', 'keputusan', 'keterangan'], true)) {
                        continue;
                    }
                    if (strcasecmp(trim((string) $val), 'Ya') === 0) {
                        $met[] = $col;
                    }
                }
                $summary = $label . ': ' . ($met !== [] ? (count($met) . ' kriteria terpenuhi (' . implode(', ', $met) . ')') : 'Tidak ada kriteria Ya');
                if (($kep = PlaybookHelper::cleanText($row['keputusan'] ?? null)) !== null) {
                    $summary .= " | Keputusan: {$kep}";
                }
                if (($ket = PlaybookHelper::cleanText($row['keterangan'] ?? null)) !== null) {
                    $summary .= " | Ket: {$ket}";
                }

                $iso = PlaybookHelper::toUtcIso($dt, $visit['tgl_registrasi'] ?? null);
                $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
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
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|{$shortKey}|{$dt}", $obs);
            }
        }
    }
}
