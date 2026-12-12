<?php

declare(strict_types=1);

/**
 * EdukasiModule — 01/02/24 Tatalaksana Edukasi Pasien & Keluarga.
 *
 * Maps `siknu.edukasi_pasien_keluarga_rj` (42k+ rows total, 16k+ in 2026) ->
 * FHIR Procedure (`category: sct|409073007`, `code: sct|84635008` + `kptl|10913`).
 */
final class EdukasiModule implements PlaybookModuleInterface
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
        return 'edukasi';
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
            SELECT e.*, pg.no_ktp AS petugas_ktp
            FROM edukasi_pasien_keluarga_rj e
            LEFT JOIN pegawai pg ON pg.nik = e.nip
            WHERE e.no_rawat = ?
            ORDER BY e.tanggal ASC
            LIMIT 3
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $bersedia = strcasecmp(trim((string) ($row['kesediaan_menerima_informasi'] ?? 'Ya')), 'Ya') === 0;

            $topics = [];
            if (($row['topik_edukasi_penyakit'] ?? '') === 'Ya') {
                $topics[] = 'Penyakit';
            }
            if (($row['topik_edukasi_rencana_tindakan'] ?? '') === 'Ya') {
                $topics[] = 'Rencana Tindakan';
            }
            if (($row['topik_edukasi_pengobatan'] ?? '') === 'Ya') {
                $topics[] = 'Pengobatan';
            }
            if (($row['topik_edukasi_hasil_layanan'] ?? '') === 'Ya') {
                $topics[] = 'Hasil Layanan';
            }
            if (($extra = PlaybookHelper::cleanText($row['informasi_tambahan'] ?? null)) !== null) {
                $topics[] = $extra;
            }

            $proc = [
                'resourceType' => 'Procedure',
                'status'       => $bersedia ? 'completed' : 'not-done',
                'category'     => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '409073007',
                        'display' => 'Education',
                    ]],
                ],
                'code' => [
                    'coding' => [
                        ['system' => 'http://snomed.info/sct', 'code' => '84635008', 'display' => 'Disease process or condition education'],
                        ['system' => 'http://terminology.kemkes.go.id/CodeSystem/kptl', 'code' => '10913', 'display' => 'Edukasi Kesehatan Individu'],
                    ],
                    'text' => $topics !== [] ? ('Edukasi: ' . implode(', ', $topics)) : 'Edukasi Pasien dan Keluarga',
                ],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $iso, 'end' => $iso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
                'note'            => [['text' => sprintf('Cara belajar: %s | Hambatan: %s', $row['cara_belajar'] ?? '-', $row['hambatan_belajar'] ?? 'Tidak Ada')]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|edukasi|{$idx}", $proc);
        }
    }
}
