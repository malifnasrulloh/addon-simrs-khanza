<?php

declare(strict_types=1);

/**
 * IgdTriaseModule — 03. Pelayanan IGD + Diseminasi SIRS 2026 Playbook Module.
 *
 * Maps `siknu` tables:
 *  - data_triase_igd (cara_masuk, alat_transportasi, alasan_kedatangan, kode_kasus, vitals)
 *  - data_triase_igdprimer & data_triase_igdsekunder (unpacking [Anamnesa]/[Keluhan] per RMTriaseIGD.java)
 *  - data_triase_igddetail_skala1..5 + master_triase_skala1..5 + master_triase_pemeriksaan
 *  - catatan_observasi_igd (serial vital sign monitoring during ER stay)
 *
 * Emits FHIR R4 resources:
 *  - ServiceRequest (rujukan-non-medis when alasan_kedatangan = 'Polisi')
 *  - Observation (74286-6 Transport mode, OC000034 Surat Pengantar Rujukan, 273887006 Triage category)
 *  - Procedure (225390008 Triage procedure)
 *  - Composition (75500-9 Triage note with ABCDE & vital sign narrative)
 *  - Observation (serial ER vitals from catatan_observasi_igd)
 */
final class IgdTriaseModule implements PlaybookModuleInterface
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
        return 'igd_triase';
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

        $this->collectTriase($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectSerialObservasiIgd($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
    }

    private function collectTriase(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $stmt = $this->mysql->prepare("
            SELECT t.*, mk.macam_kasus,
                   p.keluhan_utama AS primer_keluhan, p.kebutuhan_khusus AS primer_khusus,
                   p.catatan AS primer_catatan, p.plan AS primer_plan,
                   p.tanggaltriase AS primer_tgl, p.nik AS primer_nik,
                   pgp.no_ktp AS primer_ktp,
                   s.anamnesa_singkat AS sekunder_anamnesa, s.catatan AS sekunder_catatan,
                   s.plan AS sekunder_plan, s.tanggaltriase AS sekunder_tgl, s.nik AS sekunder_nik,
                   pgs.no_ktp AS sekunder_ktp
            FROM data_triase_igd t
            LEFT JOIN master_triase_macam_kasus mk ON mk.kode_kasus = t.kode_kasus
            LEFT JOIN data_triase_igdprimer p ON p.no_rawat = t.no_rawat
            LEFT JOIN pegawai pgp ON pgp.nik = p.nik
            LEFT JOIN data_triase_igdsekunder s ON s.no_rawat = t.no_rawat
            LEFT JOIN pegawai pgs ON pgs.nik = s.nik
            WHERE t.no_rawat = ?
            LIMIT 1
        ");
        $stmt->execute([$noRawat]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            return;
        }

        $triaseTime = $row['primer_tgl'] ?: ($row['sekunder_tgl'] ?: ($row['tgl_kunjungan'] ?? ''));
        $isoTime = PlaybookHelper::toUtcIso($triaseTime, $visit['tgl_registrasi'] ?? null);
        $petugasKtp = $row['primer_ktp'] ?: ($row['sekunder_ktp'] ?? '');
        $idPraktisi = PlaybookHelper::resolvePractitionerId($this->db, $petugasKtp, $idDokter);

        // 1. Rujukan Non Medis (SIRS 2026: Polisi / PSC / Dinsos)
        $nonMedisLocalKey = "{$noRawat}|rujukan_non_medis";
        $existingNonMedisId = $this->stateStore->getModuleResourceId($this->moduleKey(), $nonMedisLocalKey);
        $hasNonMedis = strcasecmp(trim((string) ($row['alasan_kedatangan'] ?? '')), 'Polisi') === 0;
        if ($hasNonMedis) {
            $ket = PlaybookHelper::cleanText($row['keterangan_kedatangan'] ?? '') ?? 'Kepolisian';
            $srPayload = [
                'resourceType' => 'ServiceRequest',
                'status'       => 'active',
                'intent'       => 'order',
                'category'     => [[
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '3457005',
                        'display' => 'Patient referral',
                    ]],
                ]],
                'code' => [
                    'coding' => [[
                        'system'  => 'http://terminology.kemkes.go.id',
                        'code'    => 'rujukan-non-medis',
                        'display' => 'Rujukan Non Medis',
                    ]],
                ],
                'subject'            => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'encounter'          => ['reference' => $encRef],
                'occurrenceDateTime' => $isoTime,
                'requester'          => ['display' => $ket],
                'performer'          => [[
                    'reference' => "Organization/{$this->config->orgId}",
                ]],
                'reasonCode'         => [[
                    'text' => 'Pasien diantar oleh pihak non-medis (' . $ket . ')',
                ]],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ServiceRequest', 'ServiceRequest', $nonMedisLocalKey, $srPayload);
        }

        // 2. Transport mode to hospital (LOINC 74286-6)
        $transportMap = [
            'AGD'     => ['code' => '465341007', 'display' => 'Ambulance'],
            'Sendiri' => ['code' => '71783008',  'display' => 'Car'],
            'Swasta'  => ['code' => '71783008',  'display' => 'Car'],
        ];
        $alat = trim((string) ($row['alat_transportasi'] ?? ''));
        if (isset($transportMap[$alat])) {
            $tm = $transportMap[$alat];
            $obsTransport = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $idPraktisi,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://loinc.org', 'code' => '74286-6', 'display' => 'Transport mode to hospital']],
                $isoTime,
                ['valueCodeableConcept' => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => $tm['code'], 'display' => $tm['display']]]]]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|transport", $obsTransport);
        }

        // 3. Surat Pengantar Rujukan (OC000034)
        $alasan = trim((string) ($row['alasan_kedatangan'] ?? ''));
        if ($alasan !== '' && $alasan !== '-') {
            $hasSurat = strcasecmp($alasan, 'Rujukan') === 0;
            $basedOn = null;
            if ($hasNonMedis) {
                $basedOn = [[
                    'reference' => $existingNonMedisId
                        ? "ServiceRequest/{$existingNonMedisId}"
                        : "ServiceRequest/ref:{$nonMedisLocalKey}",
                ]];
            }
            $obsSurat = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $idPraktisi,
                $encRef,
                'survey',
                'Survey',
                [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000034', 'display' => 'Surat Pengantar Rujukan']],
                $isoTime,
                ['valueBoolean' => $hasSurat],
                null,
                [],
                null,
                $basedOn
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|surat_rujukan", $obsSurat);
        }

        // 4. Triage Category Observation (SNOMED 273887006)
        $zoneTuple = $this->resolveTriageColor($row);
        if ($zoneTuple !== null) {
            $obsTriase = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $idPraktisi,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://snomed.info/sct', 'code' => '273887006', 'display' => 'Triage index (assessment scale)']],
                $isoTime,
                ['valueCodeableConcept' => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => $zoneTuple['code'], 'display' => $zoneTuple['display']]]]]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|triage_cat", $obsTriase);
        }

        // 5. Procedure - Triage (SNOMED 225390008)
        $procTriase = [
            'resourceType' => 'Procedure',
            'status'       => 'completed',
            'category'     => [
                'coding' => [[
                    'system'  => 'http://terminology.kemkes.go.id',
                    'code'    => 'TK000028',
                    'display' => 'Diagnostic procedure',
                ]],
            ],
            'code' => [
                'coding' => [[
                    'system'  => 'http://snomed.info/sct',
                    'code'    => '225390008',
                    'display' => 'Triage',
                ]],
            ],
            'subject'         => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
            'encounter'       => ['reference' => $encRef],
            'performedPeriod' => ['start' => $isoTime, 'end' => $isoTime],
            'performer'       => [['actor' => ['reference' => "Practitioner/{$idPraktisi}"]]],
        ];
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Procedure', 'Procedure', "{$noRawat}|triage_proc", $procTriase);

        // 6. Composition - Dokumen Triase (LOINC 75500-9)
        [$keluhan, $anamnesa] = self::unpackTriaseTexts($row['primer_keluhan'] ?? '', $row['sekunder_anamnesa'] ?? '');
        $abcdeSummary = $this->fetchAbcdeSummary($noRawat);
        $vitalsLine = sprintf(
            'TD: %s mmHg, Nadi: %s /mnt, RR: %s /mnt, Suhu: %s C, SpO2: %s%%, Nyeri: %s',
            $row['tekanan_darah'] ?: '-',
            $row['nadi'] ?: '-',
            $row['pernapasan'] ?: '-',
            $row['suhu'] ?: '-',
            $row['saturasi_o2'] ?: '-',
            $row['nyeri'] ?: '-'
        );
        $planText = trim((string) ($row['primer_plan'] ?: ($row['sekunder_plan'] ?: ''))) . ' '
            . trim((string) ($row['primer_catatan'] ?: ($row['sekunder_catatan'] ?: '')));

        $sections = [
            [
                'title' => 'Identitas dan Cara Datang',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '11459-5', 'display' => 'Mechanism of injury and Event history']]],
                'text'  => PlaybookHelper::xhtmlDiv(sprintf(
                    'Cara masuk: %s | Transportasi: %s | Alasan: %s | Kasus: %s',
                    $row['cara_masuk'] ?? '-',
                    $row['alat_transportasi'] ?? '-',
                    $row['alasan_kedatangan'] ?? '-',
                    $row['macam_kasus'] ?? ($row['kode_kasus'] ?? '-')
                )),
            ],
            [
                'title' => 'Keluhan Utama',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '10154-3', 'display' => 'Chief complaint Narrative - Reported']]],
                'text'  => PlaybookHelper::xhtmlDiv(trim($keluhan . ' ' . $anamnesa) ?: '-'),
            ],
            [
                'title' => 'Penilaian ABCDE',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '51848-0', 'display' => 'Evaluation note']]],
                'text'  => PlaybookHelper::xhtmlDiv($abcdeSummary !== '' ? $abcdeSummary : 'Sesuai asesmen primer/sekunder'),
            ],
            [
                'title' => 'Tanda Vital Triase',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '8716-3', 'display' => 'Vital signs']]],
                'text'  => PlaybookHelper::xhtmlDiv($vitalsLine),
            ],
        ];
        if (trim($planText) !== '') {
            $sections[] = [
                'title' => 'Rencana / Disposisi Triase',
                'code'  => ['coding' => [['system' => 'http://loinc.org', 'code' => '11302-7', 'display' => 'Emergency department Disposition Narrative']]],
                'text'  => PlaybookHelper::xhtmlDiv(trim($planText)),
            ];
        }

        $compTriase = [
            'resourceType' => 'Composition',
            'status'       => 'final',
            'type'         => ['coding' => [['system' => 'http://loinc.org', 'code' => '75500-9', 'display' => 'Triage note']]],
            'category'     => [['coding' => [['system' => 'http://loinc.org', 'code' => 'LP173421-1', 'display' => 'Report']]]],
            'subject'      => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
            'encounter'    => ['reference' => $encRef],
            'date'         => $isoTime,
            'author'       => [['reference' => "Practitioner/{$idPraktisi}"]],
            'title'        => 'Dokumen Triase IGD - ' . $noRawat,
            'custodian'    => ['reference' => "Organization/{$this->config->orgId}"],
            'section'      => $sections,
        ];
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Composition', 'Composition', "{$noRawat}|triage_comp", $compTriase);
    }

    private function collectSerialObservasiIgd(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $stmt = $this->mysql->prepare("
            SELECT o.*, pg.no_ktp AS petugas_ktp
            FROM catatan_observasi_igd o
            LEFT JOIN pegawai pg ON pg.nik = o.nip
            WHERE o.no_rawat = ?
            ORDER BY o.tgl_perawatan ASC, o.jam_rawat ASC
            LIMIT 12
        ");
        $stmt->execute([$noRawat]);
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $obsRow) {
            $dtStr = trim(($obsRow['tgl_perawatan'] ?? '') . ' ' . ($obsRow['jam_rawat'] ?? '00:00:00'));
            $iso = PlaybookHelper::toUtcIso($dtStr, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $obsRow['petugas_ktp'] ?? '', $idDokter);
            $spo2 = PlaybookHelper::parseFloat($obsRow['spo2'] ?? null);
            if ($spo2 !== null && $spo2 > 0 && $spo2 <= 100) {
                $lk = "{$noRawat}|obs_igd|{$dtStr}|spo2";
                $payload = PlaybookHelper::buildObservation(
                    $idPasien,
                    $patientName,
                    $perfId,
                    $encRef,
                    'vital-signs',
                    'Vital Signs',
                    [['system' => 'http://loinc.org', 'code' => '2708-6', 'display' => 'Oxygen saturation in Arterial blood']],
                    $iso,
                    ['valueQuantity' => ['value' => $spo2, 'unit' => '%', 'system' => 'http://unitsofmeasure.org', 'code' => '%']]
                );
                PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', $lk, $payload);
            }
        }
    }

    /**
     * Unpack RMTriaseIGD.java [Anamnesa]: and [Keluhan]: packed fields cleanly.
     *
     * @return array{0:string,1:string}
     */
    public static function unpackTriaseTexts(?string $primerKeluhan, ?string $sekunderAnamnesa): array
    {
        $pk = trim((string) ($primerKeluhan ?? ''));
        $sa = trim((string) ($sekunderAnamnesa ?? ''));
        $keluhan = $pk;
        $anamnesa = $sa;

        if ($pk !== '' && str_contains($pk, '[Anamnesa]: ')) {
            $idx = strpos($pk, '[Anamnesa]: ');
            $keluhan = trim(substr($pk, 0, $idx));
            if ($anamnesa === '') {
                $anamnesa = trim(substr($pk, $idx + 12));
            }
        }
        if ($sa !== '' && str_contains($sa, '[Keluhan]: ')) {
            $idx = strpos($sa, '[Keluhan]: ');
            $anamnesa = trim(substr($sa, 0, $idx));
            if ($keluhan === '') {
                $keluhan = trim(substr($sa, $idx + 11));
            }
        }
        return [$keluhan, $anamnesa];
    }

    /**
     * @return ?array{code:string,display:string}
     */
    private function resolveTriageColor(array $row): ?array
    {
        if (!empty($row['primer_plan'])) {
            return ['code' => '371240000', 'display' => 'Red'];
        }
        $plan = strtolower(trim((string) ($row['sekunder_plan'] ?? '')));
        return match ($plan) {
            'zona kuning' => ['code' => '371243003', 'display' => 'Yellow'],
            'zona hijau'  => ['code' => '371244009', 'display' => 'Green'],
            'zona hitam'  => ['code' => '371242008', 'display' => 'Black'],
            default       => null,
        };
    }

    private function fetchAbcdeSummary(string $noRawat): string
    {
        $parts = [];
        for ($skala = 1; $skala <= 5; $skala++) {
            try {
                $st = $this->mysql->prepare("
                    SELECT mp.nama_pemeriksaan, ms.pengkajian_skala{$skala} AS temuan
                    FROM data_triase_igddetail_skala{$skala} d
                    INNER JOIN master_triase_skala{$skala} ms ON ms.kode_skala{$skala} = d.kode_skala{$skala}
                    INNER JOIN master_triase_pemeriksaan mp ON mp.kode_pemeriksaan = ms.kode_pemeriksaan
                    WHERE d.no_rawat = ?
                ");
                $st->execute([$noRawat]);
                foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $r) {
                    $parts[] = trim("{$r['nama_pemeriksaan']}: {$r['temuan']}");
                }
            } catch (\Throwable $e) {
                // Skip if scale table differs
            }
        }
        return implode('; ', array_unique($parts));
    }
}
