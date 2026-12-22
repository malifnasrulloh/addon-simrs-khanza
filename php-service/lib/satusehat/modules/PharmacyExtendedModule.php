<?php

declare(strict_types=1);

/**
 * PharmacyExtendedModule — 04. Pelayanan Farmasi + 02. Rawat Inap MAR + SIRS 2026.
 *
 * Maps `siknu` tables:
 *  - rekonsiliasi_obat + rekonsiliasi_obat_detail_obat -> MedicationStatement
 *  - detail_pemberian_obat (joined with satu_sehat_mapping_obat KFA codes) -> MedicationAdministration
 *  - databarang + gudangbarang + jenis + kategori_barang -> 10 Survey Observations
 *    (gen-fornas-*, gen-nonfornas-*, nongen-fornas-*, nongen-nonfornas-*, total-obat-*)
 */
final class PharmacyExtendedModule implements PlaybookModuleInterface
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
        $this->orgId = trim($orgId);
    }

    public function moduleKey(): string
    {
        return 'pharmacy_extended';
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

        $this->collectRekonsiliasiObat($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectMedicationAdministration($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectPatientAlkes($noRawat, $visit, $idPasien, $patientName, $idDokter, $routeItem);
        $this->collectPharmacyCounseling($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectRekonsiliasiObat(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT ro.no_rekonsiliasi, ro.tanggal_wawancara, ro.rekonsiliasi_obat_saat,
                   pg.no_ktp AS petugas_ktp,
                   d.nama_obat, d.dosis_obat, d.frekuensi, d.cara_pemberian, d.tindak_lanjut, d.perubahan_aturan_pakai
            FROM rekonsiliasi_obat ro
            INNER JOIN rekonsiliasi_obat_detail_obat d ON d.no_rekonsiliasi = ro.no_rekonsiliasi
            LEFT JOIN pegawai pg ON pg.nik = ro.nip
            WHERE ro.no_rawat = ?
            ORDER BY ro.tanggal_wawancara ASC
            LIMIT 25
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $namaObat = PlaybookHelper::cleanText($row['nama_obat'] ?? null);
            if ($namaObat === null) {
                continue;
            }
            $saat = trim((string) ($row['rekonsiliasi_obat_saat'] ?? 'Admisi'));
            $catCode = $saat === 'Admisi' ? 'community' : ($saat === 'Pulang' ? 'outpatient' : 'inpatient');
            $iso = PlaybookHelper::toUtcIso($row['tanggal_wawancara'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $status = strtolower((string) ($row['tindak_lanjut'] ?? '')) === 'stop' ? 'stopped' : 'active';

            $dosageText = trim(implode(' ', array_filter([
                $namaObat,
                PlaybookHelper::cleanText($row['dosis_obat'] ?? null),
                PlaybookHelper::cleanText($row['frekuensi'] ?? null),
                PlaybookHelper::cleanText($row['cara_pemberian'] ?? null),
            ])));

            $kfaCoding = $this->resolveKfaByMedicationName($namaObat);
            $medConcept = ['text' => $namaObat];
            if ($kfaCoding !== null) {
                $medConcept['coding'] = [$kfaCoding];
            }

            $payload = [
                'resourceType' => 'MedicationStatement',
                'status'       => $status,
                'category'     => [
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/medication-statement-category',
                        'code'    => $catCode,
                        'display' => ucfirst($catCode),
                    ]],
                ],
                'medicationCodeableConcept' => $medConcept,
                'subject'                   => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'context'                   => ['reference' => $encRef],
                'effectiveDateTime'         => $iso,
                'dateAsserted'              => $iso,
                'informationSource'         => ['reference' => "Practitioner/{$perfId}"],
                'dosage'                    => [['text' => $dosageText]],
                'note'                      => [['text' => "Rekonsiliasi Obat ({$saat}) - Tindak lanjut: " . ($row['tindak_lanjut'] ?? 'Lanjut')]],
            ];
            if ($this->orgId !== '') {
                $payload['identifier'] = [[
                    'system' => "http://sys-ids.kemkes.go.id/medicationstatement/{$this->orgId}",
                    'value'  => "{$noRawat}|{$row['no_rekonsiliasi']}|{$idx}",
                ]];
            }
            $lk = "{$noRawat}|rekon|{$row['no_rekonsiliasi']}|{$idx}";
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'MedicationStatement', 'MedicationStatement', $lk, $payload);
        }
    }

    /**
     * Best-effort lookup of KFA coding from `databarang` + `satu_sehat_mapping_obat`
     * for free-text medication names in `rekonsiliasi_obat_detail_obat`.
     */
    private function resolveKfaByMedicationName(string $namaObat): ?array
    {
        $clean = preg_replace('/[^a-z0-9\s]/i', ' ', strtolower(trim($namaObat)));
        $tokens = array_values(array_filter(preg_split('/\s+/', (string) $clean) ?: [], static function (string $t): bool {
            return strlen($t) >= 4 && !in_array($t, ['tablet', 'kapsul', 'kaplet', 'sirup', 'injeksi', 'infus', 'salep', 'tetes'], true);
        }));
        if ($tokens === []) {
            return null;
        }
        try {
            $st = $this->mysql->prepare("
                SELECT m.obat_code, m.obat_display
                FROM databarang db
                INNER JOIN satu_sehat_mapping_obat m ON m.kode_brng = db.kode_brng
                WHERE LOWER(db.nama_brng) LIKE ?
                  AND m.obat_code IS NOT NULL AND m.obat_code != '' AND m.obat_code != '-'
                LIMIT 1
            ");
            $st->execute(['%' . $tokens[0] . '%']);
            $m = $st->fetch(\PDO::FETCH_ASSOC);
            if ($m && !empty($m['obat_code'])) {
                return [
                    'system'  => 'http://sys-ids.kemkes.go.id/kfa',
                    'code'    => trim((string) $m['obat_code']),
                    'display' => trim((string) ($m['obat_display'] ?? $namaObat)),
                ];
            }
        } catch (\Throwable $e) {
            // Best-effort lookup; fall back to text-only if schema differs in unit tests
        }
        return null;
    }

    private function collectMedicationAdministration(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT dpo.tgl_perawatan, MAX(dpo.jam) AS jam, dpo.kode_brng,
                   CASE WHEN MAX(CASE WHEN LOWER(dpo.status) = 'ranap' THEN 1 ELSE 0 END) = 1 THEN 'Ranap' ELSE 'Ralan' END AS status,
                   SUM(dpo.jml) AS total_jml, db.nama_brng, db.kode_sat,
                   smo.obat_code, smo.obat_display
            FROM detail_pemberian_obat dpo
            INNER JOIN databarang db ON db.kode_brng = dpo.kode_brng
            INNER JOIN satu_sehat_mapping_obat smo ON smo.kode_brng = dpo.kode_brng
            WHERE dpo.no_rawat = ?
              AND dpo.jml > 0
              AND smo.obat_code IS NOT NULL AND smo.obat_code != ''
            GROUP BY dpo.tgl_perawatan, dpo.kode_brng, db.nama_brng, db.kode_sat, smo.obat_code, smo.obat_display
            ORDER BY dpo.tgl_perawatan ASC
            LIMIT 25
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $kfaCode = trim((string) ($row['obat_code'] ?? ''));
            $kfaDisplay = trim((string) ($row['obat_display'] ?? $row['nama_brng']));
            if ($kfaCode === '') {
                continue;
            }
            $tgl = (string) ($row['tgl_perawatan'] ?? '');
            $iso = PlaybookHelper::toUtcIso("{$tgl} " . ($row['jam'] ?? '08:00:00'), $visit['tgl_registrasi'] ?? null);
            $catCode = strtolower((string) ($row['status'] ?? 'ralan')) === 'ranap' ? 'inpatient' : 'outpatient';
            $containedId = preg_replace('/[^A-Za-z0-9\-]/', '', $row['kode_brng']) . '-med';

            $medIdentifierSys = 'http://sys-ids.kemkes.go.id/medication/' . ($this->orgId !== '' ? $this->orgId : '00000000');
            $medValue = $containedId . '-' . str_replace('-', '', $tgl);

            $payload = [
                'resourceType' => 'MedicationAdministration',
                'contained'    => [[
                    'resourceType' => 'Medication',
                    'id'           => $containedId,
                    'meta'         => ['profile' => ['https://fhir.kemkes.go.id/r4/StructureDefinition/Medication']],
                    'identifier'   => [[
                        'system' => $medIdentifierSys,
                        'use'    => 'official',
                        'value'  => $medValue,
                    ]],
                    'code'         => [
                        'coding' => [[
                            'system'  => 'http://sys-ids.kemkes.go.id/kfa',
                            'code'    => $kfaCode,
                            'display' => $kfaDisplay,
                        ]],
                    ],
                    'status'       => 'active',
                    'extension'    => [[
                        'url'                  => 'https://fhir.kemkes.go.id/r4/StructureDefinition/MedicationType',
                        'valueCodeableConcept' => [
                            'coding' => [[
                                'system'  => 'http://terminology.kemkes.go.id/CodeSystem/medication-type',
                                'code'    => 'NC',
                                'display' => 'Non-compound',
                            ]],
                        ],
                    ]],
                ]],
                'status'   => 'completed',
                'category' => [
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/medication-admin-category',
                        'code'    => $catCode,
                        'display' => ucfirst($catCode),
                    ]],
                ],
                'medicationReference' => ['reference' => "#{$containedId}"],
                'subject'             => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'context'             => ['reference' => $encRef],
                'effectiveDateTime'   => $iso,
                'performer'           => [['actor' => ['reference' => "Practitioner/{$idDokter}"]]],
                'reasonCode'          => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/reason-medication-given',
                        'code'    => 'b',
                        'display' => 'Given as Ordered',
                    ]],
                ]],
                'dosage' => [
                    'text' => sprintf('%s %s %s', $kfaDisplay, (float) $row['total_jml'], $row['kode_sat'] ?? 'unit'),
                    'dose' => [
                        'value'  => (float) $row['total_jml'],
                        'unit'   => (string) ($row['kode_sat'] ?? 'TAB'),
                        'system' => 'http://terminology.hl7.org/CodeSystem/v3-orderableDrugForm',
                        'code'   => 'TAB',
                    ],
                ],
            ];
            $lk = "{$noRawat}|medadmin|{$tgl}|{$row['kode_brng']}";
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'MedicationAdministration', 'MedicationAdministration', $lk, $payload);
        }
    }

    /**
     * Build non-visit SIRS 2026 Pharmacy Stock & Need Survey Observations (10 metrics).
     * Classifies active items from `siknu.databarang` + `gudangbarang` + `jenis` (`J021` Formularium)
     * + `kategori_barang` (`K05` Generik).
     *
     * @return list<array{local_key:string,payload:array}>
     */
    public function collectPharmacySurveyPayloads(string $practitionerId, ?string $asOfIso = null): array
    {
        $sql = "
            SELECT
                CASE WHEN k.kode = 'K05' THEN 1 ELSE 0 END AS is_gen,
                CASE WHEN j.kdjns = 'J021' THEN 1 ELSE 0 END AS is_fornas,
                COUNT(DISTINCT db.kode_brng) AS item_count,
                COALESCE(SUM(CASE WHEN gb.stok > 0 THEN gb.stok ELSE 0 END), 0) AS total_stok,
                COALESCE(SUM(CASE WHEN db.stokminimal > 0 THEN db.stokminimal ELSE 1 END), 0) AS total_kebutuhan
            FROM databarang db
            LEFT JOIN kategori_barang k ON k.kode = db.kode_kategori
            LEFT JOIN jenis j ON j.kdjns = db.kdjns
            LEFT JOIN (
                SELECT kode_brng, SUM(stok) AS stok FROM gudangbarang GROUP BY kode_brng
            ) gb ON gb.kode_brng = db.kode_brng
            WHERE db.status = '1'
              AND db.kode_golongan NOT IN ('G09','G10','G11')
            GROUP BY is_gen, is_fornas
        ";
        $rows = $this->mysql->query($sql)->fetchAll(\PDO::FETCH_ASSOC);

        $buckets = [
            'gen-fornas'       => ['stok' => 0, 'kebutuhan' => 0, 'label' => 'obat generik formularium nasional'],
            'gen-nonfornas'    => ['stok' => 0, 'kebutuhan' => 0, 'label' => 'obat generik non formularium nasional'],
            'nongen-fornas'    => ['stok' => 0, 'kebutuhan' => 0, 'label' => 'obat non generik formularium nasional'],
            'nongen-nonfornas' => ['stok' => 0, 'kebutuhan' => 0, 'label' => 'obat non generik non formularium nasional'],
        ];
        $sumStok = 0;
        $sumKeb = 0;
        foreach ($rows as $r) {
            $key = ((int) $r['is_gen'] === 1 ? 'gen-' : 'nongen-') . ((int) $r['is_fornas'] === 1 ? 'fornas' : 'nonfornas');
            $stok = (int) round((float) $r['total_stok']);
            $keb  = (int) round((float) $r['total_kebutuhan']);
            $buckets[$key]['stok'] += $stok;
            $buckets[$key]['kebutuhan'] += $keb;
            $sumStok += $stok;
            $sumKeb += $keb;
        }

        $iso = $asOfIso ?? gmdate('Y-m-d\TH:i:s\+00:00');
        $yearStart = gmdate('Y-01-01\T00:00:00\+00:00');
        $periodKey = gmdate('Y-m');
        $out = [];

        $emitSurvey = function (string $code, string $display, int $val, bool $isPeriod) use (&$out, $practitionerId, $iso, $yearStart, $periodKey): void {
            $obs = [
                'resourceType' => 'Observation',
                'status'       => 'final',
                'category'     => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                        'code'    => 'survey',
                        'display' => 'Survey',
                    ]],
                ]],
                'code' => [
                    'coding' => [[
                        'system'  => 'http://terminology.kemkes.go.id',
                        'code'    => $code,
                        'display' => $display,
                    ]],
                ],
                'performer'    => [['reference' => "Practitioner/{$practitionerId}"]],
                'issued'       => $iso,
                'valueInteger' => max(0, $val),
            ];
            // Official Postman 04. Farmasi: *-kebutuhan uses effectivePeriod; *-stok uses effectiveDateTime.
            // Note: KEMENKES production gateway currently enforces Rules 10129/10130 (subject/encounter) on *-stok.
            if ($isPeriod) {
                $obs['effectivePeriod'] = ['start' => $yearStart, 'end' => $iso];
            } else {
                $obs['effectiveDateTime'] = $iso;
            }
            $out[] = [
                'local_key' => "pharmacy_survey|{$periodKey}|{$code}",
                'payload'   => $obs,
            ];
        };

        foreach ($buckets as $prefix => $b) {
            $emitSurvey("{$prefix}-kebutuhan", "Jumlah kebutuhan item {$b['label']}", $b['kebutuhan'], true);
            $emitSurvey("{$prefix}-stok", "Jumlah item {$b['label']} tersedia di akhir tahun", $b['stok'], false);
        }
        $emitSurvey('total-obat-kebutuhan', 'Jumlah kebutuhan obat', $sumKeb, true);
        $emitSurvey('total-obat-stok', 'Jumlah obat tersedia di akhir tahun', $sumStok, false);

        return $out;
    }

    private function collectPatientAlkes(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        callable $routeItem
    ): void {
        try {
            $st = $this->mysql->prepare("
                SELECT dpo.tgl_perawatan, MAX(dpo.jam) AS jam, dpo.kode_brng,
                       GROUP_CONCAT(DISTINCT dpo.status ORDER BY dpo.status SEPARATOR '/') AS status,
                       SUM(dpo.jml) AS total_jml, db.nama_brng, db.kode_sat,
                       sma.alkes_code, sma.alkes_system, sma.alkes_display
                FROM detail_pemberian_obat dpo
                INNER JOIN satu_sehat_mapping_alkes sma ON sma.kode_brng = dpo.kode_brng
                INNER JOIN databarang db ON db.kode_brng = dpo.kode_brng
                WHERE dpo.no_rawat = ?
                  AND dpo.jml > 0
                  AND sma.alkes_code IS NOT NULL AND sma.alkes_code != ''
                GROUP BY dpo.tgl_perawatan, dpo.kode_brng, db.nama_brng, db.kode_sat, sma.alkes_code, sma.alkes_system, sma.alkes_display
                ORDER BY dpo.tgl_perawatan ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $kfaCode = trim((string) ($row['alkes_code'] ?? ''));
            $kfaSystem = trim((string) ($row['alkes_system'] ?? '')) ?: 'http://sys-ids.kemkes.go.id/kfa';
            $kfaDisplay = trim((string) ($row['alkes_display'] ?? $row['nama_brng']));
            $namaBrng = trim((string) ($row['nama_brng'] ?? $kfaDisplay));
            if ($kfaCode === '') {
                continue;
            }
            $tgl = (string) ($row['tgl_perawatan'] ?? '');
            $kodeBrng = (string) ($row['kode_brng'] ?? '');
            $iso = PlaybookHelper::toUtcIso("{$tgl} " . ($row['jam'] ?? '08:00:00'), $visit['tgl_registrasi'] ?? null);

            $devLocalKey = "{$noRawat}|device|{$tgl}|{$kodeBrng}";
            $existingDevId = $this->stateStore->getModuleResourceId($this->moduleKey(), $devLocalKey, 'Device') ?? '';

            $devPayload = [
                'resourceType' => 'Device',
                'status'       => 'active',
                'deviceName'   => [[
                    'name' => $namaBrng,
                    'type' => 'user-friendly-name',
                ]],
                'type' => [
                    'coding' => [[
                        'system'  => $kfaSystem,
                        'code'    => $kfaCode,
                        'display' => $kfaDisplay,
                    ]],
                    'text' => $namaBrng,
                ],
            ];
            if ($this->orgId !== '') {
                $devPayload['identifier'] = [[
                    'system' => "http://sys-ids.kemkes.go.id/device/{$this->orgId}",
                    'value'  => "{$noRawat}|{$tgl}|{$kodeBrng}",
                ]];
                $devPayload['owner'] = ['reference' => "Organization/{$this->orgId}"];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Device', 'Device', $devLocalKey, $devPayload);

            $devRef = $existingDevId !== '' ? "Device/{$existingDevId}" : "Device/ref:{$devLocalKey}";
            $dusLocalKey = "{$noRawat}|deviceuse|{$tgl}|{$kodeBrng}";
            $dusPayload = [
                'resourceType' => 'DeviceUseStatement',
                'status'       => 'completed',
                'device'       => [
                    'reference' => $devRef,
                    'display'   => $kfaDisplay,
                ],
                'subject'      => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'timingPeriod' => ['start' => $iso, 'end' => $iso],
                'recordedOn'   => $iso,
                'source'       => ['reference' => "Practitioner/{$idDokter}"],
                'note'         => [[
                    'text' => sprintf('%s %s %s (%s)', $namaBrng, (float) $row['total_jml'], $row['kode_sat'] ?? 'unit', $row['status'] ?? 'Ranap'),
                ]],
            ];
            if ($this->orgId !== '') {
                $dusPayload['identifier'] = [[
                    'system' => "http://sys-ids.kemkes.go.id/deviceusestatement/{$this->orgId}",
                    'value'  => "{$noRawat}|{$tgl}|{$kodeBrng}",
                ]];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'DeviceUseStatement', 'DeviceUseStatement', $dusLocalKey, $dusPayload);
        }
    }

    private function collectPharmacyCounseling(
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
                SELECT k.*, pg.no_ktp AS petugas_ktp
                FROM konseling_farmasi k
                LEFT JOIN pegawai pg ON pg.nik = k.nip
                WHERE k.no_rawat = ?
                ORDER BY k.tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return;
        }

        foreach ($rows as $row) {
            $dtStr = trim((string) ($row['tanggal'] ?? ''));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $noteParts = array_filter([
                ($d = PlaybookHelper::cleanText($row['diagnosa'] ?? null)) ? "Diagnosa: {$d}" : null,
                ($o = PlaybookHelper::cleanText($row['obat_pemakaian'] ?? null)) ? "Obat: {$o}" : null,
                ($k = PlaybookHelper::cleanText($row['keluhan'] ?? null)) ? "Keluhan: {$k}" : null,
                ($t = PlaybookHelper::cleanText($row['tindak_lanjut'] ?? null)) ? "Tindak lanjut: {$t}" : null,
            ]);
            $proc = [
                'resourceType' => 'Procedure',
                'status'       => 'completed',
                'category'     => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '409073007',
                        'display' => 'Education',
                    ]],
                ],
                'code' => [
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '171014001',
                        'display' => 'Medical counseling',
                    ]],
                    'text' => 'Konseling Farmasi Penggunaan Obat',
                ],
                'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'       => ['reference' => $encRef],
                'performedPeriod' => ['start' => $iso, 'end' => $iso],
                'performer'       => [['actor' => ['reference' => "Practitioner/{$perfId}"]]],
            ];
            if ($noteParts !== []) {
                $proc['note'] = [['text' => substr(implode(' | ', $noteParts), 0, 500)]];
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|konseling_farmasi|{$dtStr}", $proc);
        }
    }
}
