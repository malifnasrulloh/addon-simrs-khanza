<?php

declare(strict_types=1);

/**
 * OperasiAndAnestesiModule — 02. Rawat Inap Sec 14 Laporan Operasi & Anestesi.
 *
 * Maps `siknu` tables:
 *  - laporan_operasi + operasi + paket_operasi
 *
 * Emits FHIR R4 resources:
 *  - Procedure (387713003 Surgical procedure, start=tanggal, end=selesaioperasi)
 *  - Composition (loinc.org|11504-8 Surgical operation note with sections 59774-0 Anesthesia,
 *    10219-4 Preop Diagnosis, 10223-6 Surgical Procedure, 55109-3 Complications, 29554-3 Description)
 */
final class OperasiAndAnestesiModule implements PlaybookModuleInterface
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
        return 'operasi_anestesi';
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

        $st = $this->mysql->prepare("
            SELECT lo.*, op.jenis_anasthesi, op.kategori, op.jns_tindakan,
                   pg_op.no_ktp AS operator_ktp, po.nm_perawatan AS nm_paket
            FROM laporan_operasi lo
            LEFT JOIN operasi op ON op.no_rawat = lo.no_rawat
            LEFT JOIN pegawai pg_op ON pg_op.nik = op.operator1
            LEFT JOIN paket_operasi po ON po.kode_paket = op.kode_paket
            WHERE lo.no_rawat = ?
            ORDER BY lo.tanggal ASC
            LIMIT 5
        ");
        $st->execute([$noRawat]);

        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $tgl = (string) ($row['tanggal'] ?? '');
            $selesai = (string) ($row['selesaioperasi'] ?? $tgl);
            $startIso = PlaybookHelper::toUtcIso($tgl, $visit['tgl_registrasi'] ?? null);
            $endIso = PlaybookHelper::toUtcIso($selesai, $visit['tgl_registrasi'] ?? null);
            if ($endIso < $startIso) {
                $endIso = $startIso;
            }
            $surgeonId = PlaybookHelper::resolvePractitionerId($this->db, $row['operator_ktp'] ?? '', $idDokter);
            $opName = PlaybookHelper::cleanText($row['nm_paket'] ?? null) ?? 'Tindakan Operasi';

            // 1. Surgical Procedure
            $proc = [
                'resourceType' => 'Procedure',
                'status'       => 'completed',
                'category'     => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '387713003',
                        'display' => 'Surgical procedure',
                    ]],
                ],
                'code' => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '387713003',
                        'display' => 'Surgical procedure',
                    ]],
                    'text' => $opName,
                ],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $startIso, 'end' => $endIso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$surgeonId}"]]],
            ];
            if (($n = PlaybookHelper::cleanText($row['laporan_operasi'] ?? null)) !== null) {
                $proc['note'] = [['text' => substr($n, 0, 1000)]];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|op_proc|{$idx}", $proc);

            // 2. Composition - Surgical Operation Note (LOINC 11504-8)
            $sections = [
                [
                    'title' => 'Anesthesia Section',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '59774-0', 'display' => 'Anesthesia']]],
                    'text'  => PlaybookHelper::xhtmlDiv(PlaybookHelper::cleanText($row['jenis_anasthesi'] ?? null) ?? 'Sesuai catatan anestesi'),
                ],
                [
                    'title' => 'Preoperative Diagnosis Section',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '10219-4', 'display' => 'Surgical operation note preoperative diagnosis Narrative']]],
                    'text'  => PlaybookHelper::xhtmlDiv(PlaybookHelper::cleanText($row['diagnosa_preop'] ?? null) ?? '-'),
                ],
                [
                    'title' => 'Operative Note Surgical Procedure Section',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '10223-6', 'display' => 'Surgical operation note surgical procedure Narrative']]],
                    'text'  => PlaybookHelper::xhtmlDiv(trim($opName . ' | Post-op: ' . (PlaybookHelper::cleanText($row['diagnosa_postop'] ?? null) ?? '-'))),
                ],
                [
                    'title' => 'Procedure Description Section',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '29554-3', 'display' => 'Procedure Narrative']]],
                    'text'  => PlaybookHelper::xhtmlDiv(PlaybookHelper::cleanText($row['laporan_operasi'] ?? null) ?? '-'),
                ],
                [
                    'title' => 'Complications Section',
                    'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '55109-3', 'display' => 'Complications Document']]],
                    'text'  => PlaybookHelper::xhtmlDiv('Komplikasi: ' . ($row['komplikasi'] ?? 'Tidak') . (PlaybookHelper::cleanText($row['perdarahan'] ?? null) ? " | Perdarahan: {$row['perdarahan']}" : '')),
                ],
            ];

            $comp = [
                'resourceType' => 'Composition',
                'identifier'   => [
                    'system' => "http://sys-ids.kemkes.go.id/composition/{$this->config->orgId}",
                    'value'  => "{$noRawat}|op|{$idx}",
                ],
                'status'       => 'final',
                'type'         => ['coding' => [['system' => 'http://loinc.org', 'code' => '11504-8', 'display' => 'Surgical operation note']]],
                'title'        => 'Laporan Operasi ' . $opName,
                'date'         => $endIso,
                'subject'      => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'    => ['reference' => $encRef],
                'author'       => [['reference' => "Practitioner/{$surgeonId}"]],
                'attester'     => [['mode' => 'legal', 'time' => $endIso, 'party' => ['reference' => "Practitioner/{$surgeonId}"]]],
                'custodian'    => ['reference' => "Organization/{$this->config->orgId}"],
                'event'        => [[
                    'code'   => [['coding' => [['system' => 'http://snomed.info/sct', 'code' => '387713003', 'display' => 'Surgical procedure']]]],
                    'period' => ['start' => $startIso, 'end' => $endIso],
                ]],
                'section' => $sections,
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Composition', 'Composition', "{$noRawat}|op_comp|{$idx}", $comp);
        }
    }
}
