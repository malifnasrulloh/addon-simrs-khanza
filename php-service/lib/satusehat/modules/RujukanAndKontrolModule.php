<?php

declare(strict_types=1);

/**
 * RujukanAndKontrolModule — 30. Rujukan Pasien + 01/02/03 RTL Follow-up & SPRI.
 *
 * Maps `siknu` tables:
 *  - rujuk -> ServiceRequest Patient referral (3457005 / 737492002)
 *  - bridging_surat_kontrol_bpjs (via bridging_sep) -> ServiceRequest Follow-up visit (185389009)
 *  - bridging_surat_pri_bpjs -> ServiceRequest SPRI (http://terminology.kemkes.go.id|spri)
 */
final class RujukanAndKontrolModule implements PlaybookModuleInterface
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
        return 'rujukan_kontrol';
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

        // 1. Outgoing hospital referrals (rujuk)
        $stR = $this->mysql->prepare("
            SELECT r.*, pg.no_ktp AS dokter_ktp
            FROM rujuk r
            LEFT JOIN pegawai pg ON pg.nik = r.kd_dokter
            WHERE r.no_rawat = ?
        ");
        $stR->execute([$noRawat]);
        foreach ($stR->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $noRujuk = trim((string) ($row['no_rujuk'] ?? ''));
            $iso = PlaybookHelper::toUtcIso(trim(($row['tgl_rujuk'] ?? '') . ' ' . ($row['jam'] ?? '08:00:00')), $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['dokter_ktp'] ?? '', $idDokter);
            $targetHosp = PlaybookHelper::cleanText($row['rujuk_ke'] ?? null) ?? 'Faskes Rujukan';
            $isInpatientRef = stripos((string) ($row['kat_rujuk'] ?? ''), 'inap') !== false;
            $srCode = $isInpatientRef
                ? ['system' => 'http://snomed.info/sct', 'code' => '737481003', 'display' => 'Inpatient care management']
                : ['system' => 'http://snomed.info/sct', 'code' => '737492002', 'display' => 'Outpatient care management'];
            $sr = [
                'resourceType' => 'ServiceRequest',
                'status'       => 'active',
                'intent'       => 'order',
                'category'     => [[
                    'coding' => [['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral']],
                ]],
                'code' => [
                    'coding' => [$srCode],
                    'text'   => "Rujuk ke {$targetHosp}",
                ],
                'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'          => ['reference' => $encRef],
                'occurrenceDateTime' => $iso,
                'requester'          => ['reference' => "Practitioner/{$perfId}"],
                'performer'          => [['reference' => "Practitioner/{$perfId}"]],
                'note'               => [['text' => "Tujuan: {$targetHosp} | Kategori: " . ($row['kat_rujuk'] ?? '-') . " | Diagnosa: " . ($row['keterangan_diagnosa'] ?? '-')]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ServiceRequest', 'ServiceRequest', "{$noRawat}|rujuk|{$noRujuk}", $sr);
        }

        // 2. Surat Kontrol BPJS
        $stSkdp = $this->mysql->prepare("
            SELECT sk.*
            FROM bridging_sep sep
            INNER JOIN bridging_surat_kontrol_bpjs sk ON sk.no_sep = sep.no_sep
            WHERE sep.no_rawat = ?
            LIMIT 3
        ");
        $stSkdp->execute([$noRawat]);
        foreach ($stSkdp->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $noSurat = trim((string) ($row['no_surat'] ?? ''));
            $iso = PlaybookHelper::toUtcIso(($row['tgl_rencana'] ?? $row['tgl_surat'] ?? '') . ' 08:00:00', $visit['tgl_registrasi'] ?? null);
            $sr = [
                'resourceType' => 'ServiceRequest',
                'status'       => 'active',
                'intent'       => 'plan',
                'category'     => [[
                    'coding' => [['system' => 'http://snomed.info/sct', 'code' => '3457005', 'display' => 'Patient referral']],
                ]],
                'code' => [
                    'coding' => [['system' => 'http://snomed.info/sct', 'code' => '185389009', 'display' => 'Follow-up visit']],
                    'text'   => 'Kontrol ' . ($row['nm_poli_bpjs'] ?? '') . " ({$noSurat})",
                ],
                'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'          => ['reference' => $encRef],
                'occurrenceDateTime' => $iso,
                'requester'          => ['reference' => "Practitioner/{$idDokter}"],
                'performer'          => [['reference' => "Practitioner/{$idDokter}"]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ServiceRequest', 'ServiceRequest', "{$noRawat}|skdp|{$noSurat}", $sr);
        }

        // 3. Surat Perintah Rawat Inap (SPRI)
        $stSpri = $this->mysql->prepare("SELECT * FROM bridging_surat_pri_bpjs WHERE no_rawat = ? LIMIT 2");
        $stSpri->execute([$noRawat]);
        foreach ($stSpri->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $noSurat = trim((string) ($row['no_surat'] ?? ''));
            $iso = PlaybookHelper::toUtcIso(($row['tgl_rencana'] ?? $row['tgl_surat'] ?? '') . ' 08:00:00', $visit['tgl_registrasi'] ?? null);
            $sr = [
                'resourceType' => 'ServiceRequest',
                'status'       => 'active',
                'intent'       => 'order',
                'category'     => [[
                    'coding' => [['system' => 'http://terminology.kemkes.go.id', 'code' => 'inpatient-admission', 'display' => 'Admisi Rawat Inap']],
                ]],
                'code' => [
                    'coding' => [['system' => 'http://terminology.kemkes.go.id', 'code' => 'spri', 'display' => 'Surat Perintah Rawat Inap']],
                    'text'   => "SPRI {$noSurat}",
                ],
                'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'          => ['reference' => $encRef],
                'occurrenceDateTime' => $iso,
                'requester'          => ['reference' => "Practitioner/{$idDokter}"],
                'performer'          => [['reference' => "Practitioner/{$idDokter}"]],
                'reasonCode'         => [['text' => PlaybookHelper::cleanText($row['diagnosa'] ?? null) ?? 'Rawat Inap']],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ServiceRequest', 'ServiceRequest', "{$noRawat}|spri|{$noSurat}", $sr);
        }
    }
}
