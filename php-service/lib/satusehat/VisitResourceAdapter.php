<?php

declare(strict_types=1);

/**
 * VisitResourceAdapter — collects all unsent (Jalur A) and updatable (Jalur B)
 * FHIR resources for a single visit (`no_rawat`) using SatuSehatPayloadBuilder.
 *
 * Queries match the production `siknu` schema (aligned with PayloadAdapter in
 * satusehat-panel and the CLI processors in php-service).
 */
final class VisitResourceAdapter
{
    private \PDO $mysql;
    private SatuSehatDatabase $db;
    private SatuSehatConfig $config;
    private Logger $log;
    private OrchestratorStateStore $stateStore;
    private ?SatuSehatAllergyDictionary $allergyDict = null;
    /** @var list<PlaybookModuleInterface> */
    private array $modules = [];

    public function __construct(
        \PDO $mysql,
        SatuSehatDatabase $db,
        SatuSehatConfig $config,
        Logger $log,
        OrchestratorStateStore $stateStore,
        array $modules = []
    ) {
        $this->mysql = $mysql;
        $this->db = $db;
        $this->config = $config;
        $this->log = $log;
        $this->stateStore = $stateStore;
        foreach ($modules as $mod) {
            if ($mod instanceof PlaybookModuleInterface) {
                $this->modules[] = $mod;
            }
        }
    }

    public function registerModule(PlaybookModuleInterface $module): void
    {
        $this->modules[] = $module;
    }

    /**
     * Collect all buildable resources for one visit row.
     *
     * @return array{
     *   create_items: list<array>,
     *   update_items: list<array>,
     *   existing_parent_ids: array<string,string>,
     *   held: list<array>,
     *   warnings: list<string>
     * }
     */
    public function collectVisitItems(array $visitRow): array
    {
        $noRawat = (string) ($visitRow['no_rawat'] ?? '');
        $createItems = [];
        $updateItems = [];
        $existingParentIds = [];
        $held = [];
        $warnings = [];

        if ($noRawat === '') {
            return [
                'create_items'        => $createItems,
                'update_items'        => $updateItems,
                'existing_parent_ids' => $existingParentIds,
                'held'                => $held,
                'warnings'            => $warnings,
            ];
        }

        // Resolve Patient & Practitioner IHS IDs (cached in memory & MySQL first)
        $nikPasien = trim((string) ($visitRow['no_ktp'] ?? ''));
        $nikDokter = trim((string) ($visitRow['ktpdokter'] ?? ''));

        $idPasien = $nikPasien !== '' ? ($this->db->getIhsPatient($nikPasien) ?? '') : '';
        $idDokter = $nikDokter !== '' ? ($this->db->getIhsPractitioner($nikDokter) ?? '') : '';

        if ($idPasien === '' || $idDokter === '') {
            $held[] = [
                'item'   => ['resource_type' => 'Visit', 'local_key' => $noRawat],
                'reason' => $idPasien === '' ? 'missing_patient_ihs' : 'missing_practitioner_ihs',
            ];
            return [
                'create_items'        => [],
                'update_items'        => [],
                'existing_parent_ids' => [],
                'held'                => $held,
                'warnings'            => $warnings,
            ];
        }

        // Enrich visitRow with discharge & care timestamps needed by Encounter / EoC
        $visitCtx = $this->enrichVisitContext($visitRow);
        $existingEncId = trim((string) ($visitCtx['id_encounter'] ?? ''));
        if ($existingEncId !== '' && $existingEncId !== '-') {
            $existingParentIds['Encounter'] = $existingEncId;
        }

        $routeItem = function (
            string $logicalType,
            string $localKey,
            string $existingId,
            array $persistKeys,
            array $payload,
            ?array $patchOps = null
        ) use (&$createItems, &$updateItems, &$held): void {
            if (empty($payload) || empty($payload['resourceType'])) {
                $held[] = ['item' => ['resource_type' => $logicalType, 'local_key' => $localKey], 'reason' => 'empty_payload'];
                return;
            }
            if ($this->stateStore->isEntryBlocked($logicalType, $localKey)) {
                $held[] = ['item' => ['resource_type' => $logicalType, 'local_key' => $localKey], 'reason' => 'blocked_in_sqlite'];
                return;
            }
            $cleanId = trim($existingId);
            if ($cleanId !== '' && $cleanId !== '-') {
                $updateItems[] = [
                    'resource_type' => $logicalType,
                    'fhir_type'     => (string) ($payload['resourceType'] ?? $logicalType),
                    'local_key'     => $localKey,
                    'existing_id'   => $cleanId,
                    'persist_keys'  => $persistKeys,
                    'payload'       => $payload,
                    'patch_ops'     => $patchOps,
                ];
            } else {
                $createItems[] = [
                    'resource_type' => $logicalType,
                    'local_key'     => $localKey,
                    'persist_keys'  => $persistKeys,
                    'payload'       => $payload,
                ];
            }
        };

        $this->collectEncounter($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectConditions($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectEpisodeOfCare($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectObservationTTV($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectProcedures($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectAllergies($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectCarePlans($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectClinicalImpressions($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectImmunizations($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectMedicationFamily($visitCtx, $idPasien, $idDokter, $existingParentIds, $routeItem);
        $this->collectNutritionOrders($visitCtx, $idPasien, $idDokter, $routeItem);
        $this->collectLabAndRad($visitCtx, $idPasien, $idDokter, $existingParentIds, $routeItem, $warnings);
        $this->collectQuestionnaireResponses($visitCtx, $idPasien, $idDokter, $routeItem);

        // Execute 2026/2027 Playbook Modules safely (isolated per module so partial schema differences never drop core visits)
        foreach ($this->modules as $module) {
            try {
                $module->collect($visitCtx, $idPasien, $idDokter, $existingParentIds, $routeItem);
            } catch (\Throwable $e) {
                $warnings[] = "Module {$module->moduleKey()} error ({$noRawat}): " . $e->getMessage();
                $this->log->warning("[MODULE:{$module->moduleKey()}] {$noRawat}: " . $e->getMessage());
            }
        }

        $this->collectComposition($visitCtx, $idPasien, $idDokter, $createItems, $routeItem);

        return [
            'create_items'        => $createItems,
            'update_items'        => $updateItems,
            'existing_parent_ids' => $existingParentIds,
            'held'                => $held,
            'warnings'            => $warnings,
        ];
    }

    private function enrichVisitContext(array $row): array
    {
        $noRawat = $row['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT
                    COALESCE(nj.tanggal, ni.tanggal) AS tgl_keluar_nota,
                    COALESCE(nj.jam, ni.jam) AS jam_keluar_nota,
                    (SELECT CONCAT(pr2.tgl_perawatan, ' ', pr2.jam_rawat)
                     FROM pemeriksaan_ralan pr2
                     WHERE pr2.no_rawat = ?
                     ORDER BY pr2.tgl_perawatan DESC, pr2.jam_rawat DESC LIMIT 1) AS waktu_perawatan_ralan,
                    (SELECT CONCAT(pn2.tgl_perawatan, ' ', pn2.jam_rawat)
                     FROM pemeriksaan_ranap pn2
                     WHERE pn2.no_rawat = ?
                     ORDER BY pn2.tgl_perawatan DESC, pn2.jam_rawat DESC LIMIT 1) AS waktu_perawatan_ranap,
                    ki_last.kd_kamar AS ki_kd_kamar,
                    k_last.kd_bangsal AS ki_kd_bangsal,
                    b_last.nm_bangsal AS ki_nm_bangsal,
                    ki_last.stts_pulang AS ki_stts_pulang,
                    ki_last.tgl_masuk AS ki_tgl_masuk,
                    ki_last.jam_masuk AS ki_jam_masuk,
                    ki_last.tgl_keluar AS ki_tgl_keluar,
                    ki_last.jam_keluar AS ki_jam_keluar,
                    pm.tanggal AS mati_tanggal,
                    pm.jam AS mati_jam,
                    pm.temp_meninggal AS mati_tempat,
                    ti.alasan_kedatangan AS igd_alasan_kedatangan,
                    ti.kode_kasus AS igd_kode_kasus
                FROM reg_periksa rp
                LEFT JOIN nota_jalan nj ON nj.no_rawat = rp.no_rawat
                LEFT JOIN nota_inap ni ON ni.no_rawat = rp.no_rawat
                LEFT JOIN kamar_inap ki_last ON ki_last.no_rawat = rp.no_rawat
                    AND ki_last.tgl_masuk = (
                        SELECT MAX(ki2.tgl_masuk) FROM kamar_inap ki2 WHERE ki2.no_rawat = rp.no_rawat
                    )
                LEFT JOIN kamar k_last ON k_last.kd_kamar = ki_last.kd_kamar
                LEFT JOIN bangsal b_last ON b_last.kd_bangsal = k_last.kd_bangsal
                LEFT JOIN pasien_mati pm ON pm.no_rkm_medis = rp.no_rkm_medis
                    AND pm.tanggal >= DATE_SUB(rp.tgl_registrasi, INTERVAL 1 DAY)
                    AND pm.tanggal <= DATE_ADD(rp.tgl_registrasi, INTERVAL 60 DAY)
                LEFT JOIN data_triase_igd ti ON ti.no_rawat = rp.no_rawat
                WHERE rp.no_rawat = ?
                ORDER BY ki_last.jam_masuk DESC
                LIMIT 1
            ");
            $stmt->execute([$noRawat, $noRawat, $noRawat]);
            $ext = $stmt->fetch(PDO::FETCH_ASSOC) ?: [];
            $resolvedDis = self::resolveDischargeDateTime([
                'status_lanjut'   => $row['status_lanjut'] ?? 'Ralan',
                'tgl_registrasi'  => $row['tgl_registrasi'] ?? '',
                'jam_reg'         => $row['jam_reg'] ?? '00:00:00',
                'tgl_keluar_nota' => $ext['tgl_keluar_nota'] ?? null,
                'jam_keluar_nota' => $ext['jam_keluar_nota'] ?? null,
                'ki_tgl_keluar'   => $ext['ki_tgl_keluar'] ?? null,
                'ki_jam_keluar'   => $ext['ki_jam_keluar'] ?? null,
            ]);
            if (!empty($resolvedDis['skipped_nota'])) {
                $this->log->info("[SKIP] {$noRawat}: Ignored implausible nota discharge date {$ext['tgl_keluar_nota']} {$ext['jam_keluar_nota']}");
            }
            if ($resolvedDis['tgl_keluar'] !== '') {
                $row['tgl_keluar'] = $resolvedDis['tgl_keluar'];
                $row['jam_keluar'] = $resolvedDis['jam_keluar'];
                $row['waktu_pulang'] = trim($row['tgl_keluar'] . ' ' . $row['jam_keluar']);
            } elseif (!empty($row['tgl_keluar']) && $row['tgl_keluar'] !== '0000-00-00') {
                $row['waktu_pulang'] = trim($row['tgl_keluar'] . ' ' . ($row['jam_keluar'] ?? '00:00:00'));
            } else {
                $row['tgl_keluar'] = '';
                $row['jam_keluar'] = '';
                $row['waktu_pulang'] = '';
            }
            $isRanap = strtolower((string) ($row['status_lanjut'] ?? '')) === 'ranap';
            $row['waktu_perawatan'] = $isRanap
                ? ($ext['waktu_perawatan_ranap'] ?: ($ext['waktu_perawatan_ralan'] ?? null))
                : ($ext['waktu_perawatan_ralan'] ?? null);
            $row['kd_bangsal'] = $ext['ki_kd_bangsal'] ?? ($row['kd_bangsal'] ?? '');
            $row['nm_bangsal'] = $ext['ki_nm_bangsal'] ?? ($row['nm_bangsal'] ?? '');
            $row['stts_pulang'] = $ext['ki_stts_pulang'] ?? '';
            $row['igd_alasan_kedatangan'] = $ext['igd_alasan_kedatangan'] ?? '';
            $row['igd_kode_kasus'] = $ext['igd_kode_kasus'] ?? '';
            $deathCtx = [
                'status_lanjut'  => $row['status_lanjut'] ?? 'Ralan',
                'tgl_registrasi' => $row['tgl_registrasi'] ?? '',
                'ki_tgl_keluar'  => $ext['ki_tgl_keluar'] ?? null,
                'stts_pulang'    => $row['stts_pulang'],
                'stts'           => $row['stts'] ?? '',
                'mati_tanggal'   => $ext['mati_tanggal'] ?? null,
            ];
            $row['is_dead'] = self::isVisitDeathEvent($deathCtx);
            if ($row['is_dead']) {
                $row['mati_tanggal'] = $ext['mati_tanggal'] ?? null;
                $row['mati_jam'] = $ext['mati_jam'] ?? null;
                $row['mati_tempat'] = $ext['mati_tempat'] ?? '';
                $tempMati = strtolower((string) $row['mati_tempat']);
                $row['is_doa'] = str_contains($tempMati, 'doa');
            } else {
                $row['mati_tanggal'] = null;
                $row['mati_jam'] = null;
                $row['mati_tempat'] = '';
                $row['is_doa'] = false;
            }
        } catch (\Throwable $e) {
            // Best-effort enrichment
        }
        return $row;
    }

    /**
     * Decide whether a visit is genuinely the patient's death encounter (not an earlier
     * healthy/unrelated visit within 60 days of pasien_mati.tanggal).
     */
    public static function isVisitDeathEvent(array $row): bool
    {
        $sttsReg = strtolower(trim((string) ($row['stts'] ?? '')));
        $sttsPulang = strtolower(trim((string) ($row['stts_pulang'] ?? '')));
        if ($sttsReg === 'meninggal' || $sttsPulang === 'meninggal') {
            return true;
        }

        $matiTgl = trim((string) ($row['mati_tanggal'] ?? ''));
        if ($matiTgl === '' || $matiTgl === '0000-00-00') {
            return false;
        }
        $regTgl = trim((string) ($row['tgl_registrasi'] ?? ''));
        $matiTs = strtotime($matiTgl);
        $regTs = $regTgl !== '' ? strtotime($regTgl) : false;
        if ($matiTs === false || $regTs === false) {
            return false;
        }

        $isRanap = strtolower(trim((string) ($row['status_lanjut'] ?? ''))) === 'ranap';
        if ($isRanap) {
            $kiKeluar = trim((string) ($row['ki_tgl_keluar'] ?? ''));
            if ($kiKeluar !== '' && $kiKeluar !== '0000-00-00') {
                $kiTs = strtotime($kiKeluar);
                if ($kiTs === false) {
                    return false;
                }
                return $matiTs >= ($regTs - 86400) && $matiTs <= ($kiTs + 86400);
            }
            return $matiTs >= ($regTs - 86400);
        }

        return abs($matiTs - $regTs) <= 86400;
    }

    /**
     * Resolve discharge timestamp safely:
     *  - Ranap prefers kamar_inap.tgl_keluar (clinical discharge) over cashier nota_inap.
     *  - Cashier nota_jalan/nota_inap dates in the future (> now + 1h), before registration
     *    (-1d), or >30 days after kamar_inap discharge (or registration for Ralan) are ignored.
     *
     * @return array{tgl_keluar:string, jam_keluar:string, skipped_nota:bool}
     */
    public static function resolveDischargeDateTime(array $row, ?int $nowTs = null): array
    {
        $now = $nowTs ?? time();
        $isRanap = strtolower(trim((string) ($row['status_lanjut'] ?? ''))) === 'ranap';
        $regTgl = trim((string) ($row['tgl_registrasi'] ?? ''));
        $regTs = ($regTgl !== '' && $regTgl !== '0000-00-00') ? strtotime($regTgl) : false;

        $kiTgl = trim((string) ($row['ki_tgl_keluar'] ?? ''));
        $kiJam = trim((string) ($row['ki_jam_keluar'] ?? '')) ?: '00:00:00';
        $kiValid = $kiTgl !== '' && $kiTgl !== '0000-00-00' && strtotime($kiTgl) !== false;

        $notaTgl = trim((string) ($row['tgl_keluar_nota'] ?? ''));
        $notaJam = trim((string) ($row['jam_keluar_nota'] ?? '')) ?: '00:00:00';
        $notaValid = $notaTgl !== '' && $notaTgl !== '0000-00-00';
        $notaTs = $notaValid ? strtotime($notaTgl . ' ' . $notaJam) : false;
        $notaRejected = false;

        if ($notaValid) {
            if ($notaTs === false || $notaTs > ($now + 3600)) {
                $notaRejected = true;
            } elseif ($regTs !== false && $notaTs < ($regTs - 86400)) {
                $notaRejected = true;
            } elseif ($kiValid && abs($notaTs - strtotime($kiTgl)) > (30 * 86400)) {
                $notaRejected = true;
            } elseif (!$isRanap && $regTs !== false && ($notaTs - $regTs) > (30 * 86400)) {
                $notaRejected = true;
            }
        }

        if ($isRanap && $kiValid) {
            return ['tgl_keluar' => $kiTgl, 'jam_keluar' => $kiJam, 'skipped_nota' => $notaRejected];
        }
        if ($notaValid && !$notaRejected) {
            return ['tgl_keluar' => $notaTgl, 'jam_keluar' => $notaJam, 'skipped_nota' => false];
        }
        if ($kiValid) {
            return ['tgl_keluar' => $kiTgl, 'jam_keluar' => $kiJam, 'skipped_nota' => $notaRejected];
        }

        return ['tgl_keluar' => '', 'jam_keluar' => '', 'skipped_nota' => $notaRejected];
    }

    /**
     * Detect whether a visit bundle creates an SMPK Death Certificate Composition (LOINC 64297-5)
     * while an Encounter update with hospitalization.dischargeDisposition is pending in Phase 2.
     */
    public static function requiresEncounterDischargeFlush(array $built): bool
    {
        $hasDeathCert = false;
        foreach ($built['bundle']['entry'] ?? [] as $entry) {
            $res = $entry['resource'] ?? [];
            if (($res['resourceType'] ?? '') !== 'Composition') {
                continue;
            }
            foreach ($res['type']['coding'] ?? [] as $coding) {
                if (($coding['code'] ?? '') === '64297-5') {
                    $hasDeathCert = true;
                    break 2;
                }
            }
        }
        if (!$hasDeathCert) {
            return false;
        }
        foreach ($built['update_items'] ?? [] as $uItem) {
            if (
                ($uItem['resource_type'] ?? '') === 'Encounter'
                && !empty($uItem['payload']['hospitalization']['dischargeDisposition'])
            ) {
                return true;
            }
        }
        return false;
    }

    private function collectEncounter(array $row, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $row['no_rawat'];
        $existingId = trim((string) ($row['id_encounter'] ?? ''));
        $isRanap = strtolower((string) ($row['status_lanjut'] ?? '')) === 'ranap';

        $diagnoses = $this->db->fetchDiagnoses($noRawat);
        $hasDischarge = !empty($row['tgl_keluar']);
        $isDoa = !empty($row['is_doa']);
        $serviceType = ServiceTypeTerminology::codingDetailed(
            (string) ($row['kd_poli'] ?? ''),
            (string) ($row['status_lanjut'] ?? 'Ralan'),
            (string) ($row['nm_poli'] ?? ''),
            (string) ($row['kd_bangsal'] ?? ''),
            $isDoa,
            (string) ($row['nm_bangsal'] ?? '')
        );

        $applyPlaybookEncounterFields = function (array $payload, string $status) use ($row, $serviceType, $isDoa): array {
            $payload['serviceType'] = $serviceType;
            if ($isDoa) {
                $payload['reasonCode'] = [[
                    'coding' => [[
                        'system'  => 'http://snomed.info/sct',
                        'code'    => '63238001',
                        'display' => 'Dead on arrival at hospital',
                    ]],
                    'text' => 'Dead on arrival at hospital',
                ]];
            }
            if ($status === 'finished' || (!empty($row['is_dead']) && $hasDischarge)) {
                $disp = $this->resolveDischargeDisposition($row);
                if ($disp !== null) {
                    $payload['hospitalization']['dischargeDisposition'] = $disp;
                }
            }
            return $payload;
        };

        if ($existingId === '' || $existingId === '-') {
            $status = $isRanap ? 'in-progress' : 'arrived';
            $idEoc = $this->db->getSavedEpisodeOfCareId($noRawat);
            $payload = SatuSehatPayloadBuilder::encounter(
                $this->config->orgId,
                $row,
                $idPasien,
                $idDokter,
                $status,
                [],
                '',
                $idEoc
            );
            $payload = $applyPlaybookEncounterFields($payload, $status);
            $routeItem('Encounter', $noRawat, '', [
                'table'  => 'satu_sehat_encounter',
                'id_col' => 'id_encounter',
                'keys'   => ['no_rawat' => $noRawat],
            ], $payload, null);
            return;
        }

        // Already exists: determine target lifecycle status for Phase 2 delta check
        if ($hasDischarge && !empty($diagnoses)) {
            $targetStatus = 'finished';
        } elseif ($isRanap || !empty($row['waktu_perawatan']) || $hasDischarge) {
            $targetStatus = 'in-progress';
        } else {
            return; // Still arrived with no examination/discharge yet
        }

        $idEoc = $this->db->getSavedEpisodeOfCareId($noRawat);
        $payload = SatuSehatPayloadBuilder::encounter(
            $this->config->orgId,
            $row,
            $idPasien,
            $idDokter,
            $targetStatus,
            $targetStatus === 'finished' ? $diagnoses : [],
            $existingId,
            $idEoc
        );
        $payload = $applyPlaybookEncounterFields($payload, $targetStatus);

        $boundaries = SatuSehatPayloadBuilder::resolveEncounterBoundaries($row);
        $statusHistory = SatuSehatPayloadBuilder::buildEncounterStatusHistory($boundaries, $targetStatus);
        $ops = [['op' => 'replace', 'path' => '/status', 'value' => $targetStatus]];
        $ops[] = ['op' => 'replace', 'path' => '/serviceType', 'value' => $serviceType];
        if (!empty($payload['hospitalization']['dischargeDisposition'])) {
            $ops[] = [
                'op'    => 'replace',
                'path'  => '/hospitalization',
                'value' => $payload['hospitalization'],
            ];
        }
        $endTime = $targetStatus === 'finished' ? $boundaries['t2'] : $boundaries['t1'];
        if ($endTime !== null) {
            $ops[] = ['op' => 'replace', 'path' => '/period/end', 'value' => $endTime];
        }
        $validHistory = array_values(array_filter(
            $statusHistory,
            static fn($e) => ($e['period']['start'] ?? null) !== null && ($e['period']['end'] ?? null) !== null
        ));
        if ($validHistory !== []) {
            $ops[] = ['op' => 'replace', 'path' => '/statusHistory', 'value' => $validHistory];
        }

        $routeItem('Encounter', $noRawat, $existingId, [
            'table'  => 'satu_sehat_encounter',
            'id_col' => 'id_encounter',
            'keys'   => ['no_rawat' => $noRawat],
        ], $payload, $ops);
    }

    /**
     * Map Khanza discharge flags into SATUSEHAT hospitalization.dischargeDisposition
     * (HL7 discharge-disposition for home/oth, Kemkes CodeSystem for exp-lt48h/exp-gt48h).
     */
    private function resolveDischargeDisposition(array $row): ?array
    {
        if (!empty($row['is_dead'])) {
            $startTs = strtotime(trim(($row['tgl_registrasi'] ?? '') . ' ' . ($row['jam_reg'] ?? '00:00:00')));
            $endStr = !empty($row['mati_tanggal'])
                ? trim($row['mati_tanggal'] . ' ' . ($row['mati_jam'] ?? '00:00:00'))
                : ($row['waktu_pulang'] ?? '');
            $endTs = $endStr !== '' ? strtotime($endStr) : false;
            $hours = ($startTs !== false && $endTs !== false) ? max(0.0, ($endTs - $startTs) / 3600.0) : 0.0;
            $code = $hours >= 48.0 ? 'exp-gt48h' : 'exp-lt48h';
            $disp = $hours >= 48.0 ? 'Meninggal >48 jam' : 'Meninggal <48 jam';
            return [
                'coding' => [[
                    'system'  => 'http://terminology.kemkes.go.id/CodeSystem/discharge-disposition',
                    'code'    => $code,
                    'display' => $disp,
                ]],
            ];
        }

        $sttsPulang = strtolower(trim((string) ($row['stts_pulang'] ?? '')));
        $sttsReg = strtolower(trim((string) ($row['stts'] ?? '')));
        if ($sttsReg === 'dirujuk' || str_contains($sttsPulang, 'rujuk') || str_contains($sttsPulang, 'pindah') || str_contains($sttsPulang, 'aps') || str_contains($sttsPulang, 'paksa') || str_contains($sttsPulang, 'permintaan sendiri') || $sttsReg === 'pulang paksa' || $sttsPulang === 'lain-lain') {
            return [
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/discharge-disposition',
                    'code'    => 'oth',
                    'display' => 'Other',
                ]],
            ];
        }

        return [
            'coding' => [[
                'system'  => 'http://terminology.hl7.org/CodeSystem/discharge-disposition',
                'code'    => 'home',
                'display' => 'Home',
            ]],
        ];
    }

    private function collectConditions(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT dp.*, pn.nm_penyakit, sse.id_encounter, pg.nama AS nm_dokter,
                       IFNULL(ssc.id_condition, '') AS id_condition
                FROM diagnosa_pasien dp
                LEFT JOIN penyakit pn ON pn.kd_penyakit = dp.kd_penyakit
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = dp.no_rawat
                LEFT JOIN reg_periksa rp ON rp.no_rawat = dp.no_rawat
                LEFT JOIN pegawai pg ON pg.nik = rp.kd_dokter
                LEFT JOIN satu_sehat_condition ssc ON ssc.no_rawat = dp.no_rawat
                    AND ssc.kd_penyakit = dp.kd_penyakit AND ssc.status = dp.status
                WHERE dp.no_rawat = ?
            ");
            $stmt->execute([$noRawat]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $row['tgl_registrasi'] = $visit['tgl_registrasi'];
                $row['jam_reg'] = $visit['jam_reg'];
                $row['nm_pasien'] = $visit['nm_pasien'];
                $row['no_ktp'] = $visit['no_ktp'];
                $existingId = trim((string) ($row['id_condition'] ?? ''));
                $p = SatuSehatPayloadBuilder::condition(
                    $row,
                    $idPasien,
                    $existingId,
                    $idDokter,
                    $row['nm_dokter'] ?? ''
                );
                if ($p === null) {
                    continue;
                }
                $p['onsetDateTime'] = SatuSehatPayloadBuilder::sanitizeDateTime($row['tgl_registrasi'] ?? null, $row['jam_reg'] ?? null, $row);
                if (isset($p['recordedDate']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['recordedDate'])) {
                    $p['recordedDate'] .= 'T00:00:00+07:00';
                }
                if (empty($p['recordedDate'])) {
                    $p['recordedDate'] = $p['onsetDateTime'];
                }
                if (isset($p['onsetDateTime']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $p['onsetDateTime'])) {
                    $p['onsetDateTime'] .= 'T00:00:00+07:00';
                }
                $statusKey = (string) ($row['status'] ?? 'Ralan');
                $localKey = "{$noRawat}|{$row['kd_penyakit']}|{$statusKey}";
                $ops = $existingId !== '' ? SatuSehatPayloadBuilder::payloadToPatchOps($p) : null;
                $routeItem('Condition', $localKey, $existingId, [
                    'table'  => 'satu_sehat_condition',
                    'id_col' => 'id_condition',
                    'keys'   => ['no_rawat' => $noRawat, 'kd_penyakit' => $row['kd_penyakit'], 'status' => $statusKey],
                ], $p, $ops);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Condition query skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectEpisodeOfCare(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT dp.kd_penyakit, py.nm_penyakit, dp.status,
                       sse.id_encounter, ssc.id_condition,
                       IFNULL(sseo.id_episode_of_care, '') AS id_episode_of_care
                FROM diagnosa_pasien dp
                LEFT JOIN penyakit py ON py.kd_penyakit = dp.kd_penyakit
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = dp.no_rawat
                LEFT JOIN satu_sehat_condition ssc ON ssc.no_rawat = dp.no_rawat
                    AND ssc.kd_penyakit = dp.kd_penyakit AND ssc.status = dp.status
                LEFT JOIN satu_sehat_episode_of_care sseo ON sseo.no_rawat = dp.no_rawat
                    AND sseo.kd_penyakit = dp.kd_penyakit AND sseo.status = dp.status
                WHERE dp.no_rawat = ?
            ");
            $stmt->execute([$noRawat]);
            $hasDischarge = !empty($visit['tgl_keluar']);
            $seenEocKeys = [];
            $seenEocIds = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $type = EpisodeOfCareType::fromIcdCode((string) ($row['kd_penyakit'] ?? ''));
                if ($type === null) {
                    continue;
                }
                $localKey = "{$noRawat}|{$row['kd_penyakit']}|{$row['status']}";
                $existingId = trim((string) ($row['id_episode_of_care'] ?? ''));
                if ($existingId === '-') {
                    $existingId = '';
                }
                // Deduplicate duplicate rows in satu_sehat_episode_of_care (no UNIQUE index on table)
                if (isset($seenEocKeys[$localKey]) || ($existingId !== '' && isset($seenEocIds[$existingId]))) {
                    continue;
                }
                $seenEocKeys[$localKey] = true;
                if ($existingId !== '') {
                    $seenEocIds[$existingId] = true;
                }

                // SATUSEHAT Rule 10110 forbids POSTing a new EpisodeOfCare directly with status='finished'.
                // Create as 'active' first; subsequent Phase 2 sync will PATCH it to 'finished'.
                $status = ($existingId !== '' && $hasDischarge) ? 'finished' : 'active';
                $ctx = array_merge($visit, $row);
                $diagnoses = !empty($row['id_condition']) ? [['id_condition' => $row['id_condition'], 'nm_penyakit' => $row['nm_penyakit'] ?? '']] : [];
                $payload = SatuSehatPayloadBuilder::episodeOfCare(
                    $this->config->orgId,
                    $ctx,
                    $idPasien,
                    $idDokter,
                    $status,
                    $type,
                    $existingId,
                    $diagnoses
                );
                if ($payload === null) {
                    continue;
                }
                $patchOps = null;
                if ($existingId !== '') {
                    $patchOps = [['op' => 'replace', 'path' => '/status', 'value' => $status]];
                    if ($status === 'finished' && !empty($payload['period']['end'])) {
                        $patchOps[] = ['op' => 'replace', 'path' => '/period/end', 'value' => $payload['period']['end']];
                    }
                    if (!empty($payload['diagnosis'])) {
                        $patchOps[] = ['op' => 'replace', 'path' => '/diagnosis', 'value' => $payload['diagnosis']];
                    }
                }
                $routeItem('EpisodeOfCare', $localKey, $existingId, [
                    'table'  => 'satu_sehat_episode_of_care',
                    'id_col' => 'id_episode_of_care',
                    'keys'   => ['no_rawat' => $noRawat, 'kd_penyakit' => $row['kd_penyakit'], 'status' => $row['status']],
                ], $payload, $patchOps);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] EpisodeOfCare query skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectObservationTTV(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        $defs = ObservationTTVDictionary::getDefinitions();
        foreach (['Ralan' => 'pemeriksaan_ralan', 'Ranap' => 'pemeriksaan_ranap'] as $statusRawat => $table) {
            try {
                $stmt = $this->mysql->prepare("
                    SELECT pr.*, sse.id_encounter, pg.nama, pg.no_ktp AS ktpdokter,
                           pr.tgl_perawatan AS tgl_observasi, pr.jam_rawat AS jam_observasi
                    FROM {$table} pr
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                    LEFT JOIN pegawai pg ON pg.nik = pr.nip
                    WHERE pr.no_rawat = ?
                ");
                $stmt->execute([$noRawat]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $row['nm_pasien'] = $visit['nm_pasien'];
                    $row['no_ktp'] = $visit['no_ktp'];
                    $row['status_rawat'] = $statusRawat;
                    $examinerIhs = !empty($row['ktpdokter']) ? ($this->db->getIhsPractitioner((string) $row['ktpdokter']) ?? $idDokter) : $idDokter;

                    foreach ($defs as $ttvKey => $def) {
                        $val = trim((string) ($row[$def['db_column']] ?? ''));
                        if ($val === '' || $val === '-' || $val === '0') {
                            continue;
                        }
                        $existingId = '';
                        try {
                            $st = $this->mysql->prepare("SELECT {$def['state_id_col']} FROM {$def['state_table']} WHERE no_rawat = ? AND tgl_perawatan = ? AND jam_rawat = ? AND status = ? LIMIT 1");
                            $st->execute([$noRawat, $row['tgl_perawatan'], $row['jam_rawat'], $statusRawat]);
                            $existingId = trim((string) ($st->fetchColumn() ?: ''));
                            if ($existingId === '-') {
                                $existingId = '';
                            }
                        } catch (\Throwable $e) {
                            $existingId = '';
                        }

                        $ttvRow = $row;
                        $ttvRow['value'] = $val;
                        $payload = SatuSehatPayloadBuilder::observationTTV($ttvRow, $idPasien, $examinerIhs, $def, $existingId);
                        if (empty($payload) || empty($payload['resourceType'])) {
                            $this->log->info("[SKIP] ObservationTTV {$noRawat} {$ttvKey}: invalid/typo datetime {$row['tgl_perawatan']} {$row['jam_rawat']}");
                            continue;
                        }
                        $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam_rawat']}|{$statusRawat}|{$ttvKey}";
                        $routeItem('ObservationTTV', $localKey, $existingId, [
                            'table'  => $def['state_table'],
                            'id_col' => $def['state_id_col'],
                            'keys'   => [
                                'no_rawat'      => $noRawat,
                                'tgl_perawatan' => $row['tgl_perawatan'],
                                'jam_rawat'     => $row['jam_rawat'],
                                'status'        => $statusRawat,
                            ],
                        ], $payload, null);
                    }
                }
            } catch (\Throwable $e) {
                $this->log->debug("[ADAPTER] ObservationTTV {$table} skipped for {$noRawat}: " . $e->getMessage());
            }
        }
    }

    private function collectProcedures(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT pp.kode, py.deskripsi_panjang, pp.status,
                       sse.id_encounter, pg.nama AS nama_dokter,
                       IFNULL(ssp.id_procedure, '') AS id_procedure
                FROM prosedur_pasien pp
                JOIN icd9 py ON py.kode = pp.kode
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pp.no_rawat
                LEFT JOIN reg_periksa rp ON rp.no_rawat = pp.no_rawat
                LEFT JOIN pegawai pg ON pg.nik = rp.kd_dokter
                LEFT JOIN satu_sehat_procedure ssp ON ssp.no_rawat = pp.no_rawat AND ssp.kode = pp.kode AND ssp.status = pp.status
                WHERE pp.no_rawat = ?
            ");
            $stmt->execute([$noRawat]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ctx = array_merge($visit, $row);
                $ctx['waktu_registrasi'] = $visit['tgl_registrasi'] . 'T' . $visit['jam_reg'] . '+07:00';
                $existingId = trim((string) ($row['id_procedure'] ?? ''));
                $payload = SatuSehatPayloadBuilder::procedure($ctx, $idPasien, $existingId, $idDokter, $row['nama_dokter'] ?? '');
                $localKey = "{$noRawat}|{$row['kode']}|{$row['status']}";
                $routeItem('Procedure', $localKey, $existingId, [
                    'table'  => 'satu_sehat_procedure',
                    'id_col' => 'id_procedure',
                    'keys'   => ['no_rawat' => $noRawat, 'kode' => $row['kode'], 'status' => $row['status']],
                ], $payload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Procedure skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectAllergies(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        if ($this->allergyDict === null) {
            $cacheFile = dirname(__DIR__, 2) . '/cache/alergisatusehat.iyem';
            $this->allergyDict = new SatuSehatAllergyDictionary($cacheFile, $this->log);
        }
        foreach (['Ralan' => 'pemeriksaan_ralan', 'Ranap' => 'pemeriksaan_ranap'] as $status => $table) {
            try {
                $stmt = $this->mysql->prepare("
                    SELECT pr.no_rawat, pr.alergi, pr.tgl_perawatan, pr.jam_rawat,
                           pg.nama, sse.id_encounter,
                           IFNULL(ssai.id_allergy_intolerance, '') AS id_allergy
                    FROM {$table} pr
                    LEFT JOIN pegawai pg ON pg.nik = pr.nip
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                    LEFT JOIN satu_sehat_allergy_intolerance ssai ON ssai.no_rawat = pr.no_rawat
                        AND ssai.tgl_perawatan = pr.tgl_perawatan
                        AND ssai.jam_rawat = pr.jam_rawat
                        AND ssai.status = ?
                    WHERE pr.no_rawat = ? AND pr.alergi IS NOT NULL AND pr.alergi != '' AND pr.alergi != '-'
                ");
                $stmt->execute([$status, $noRawat]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $ctx = array_merge($visit, $row, ['status' => $status]);
                    $allergyData = $this->allergyDict->lookup((string) ($row['alergi'] ?? ''));
                    if (!SatuSehatAllergyDictionary::isSendable($allergyData)) {
                        $this->log->debug("[ADAPTER] {$noRawat}: Skipping unmapped allergy keyword '{$row['alergi']}'");
                        continue;
                    }
                    $existingId = trim((string) ($row['id_allergy'] ?? ''));
                    $payload = SatuSehatPayloadBuilder::allergyIntolerance(
                        $ctx,
                        $allergyData,
                        $idPasien,
                        $idDokter,
                        $this->config->orgId,
                        $existingId
                    );
                    $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam_rawat']}|{$status}";
                    $ops = $existingId !== '' ? SatuSehatPayloadBuilder::payloadToPatchOps($payload) : null;
                    $routeItem('AllergyIntolerance', $localKey, $existingId, [
                        'table'  => 'satu_sehat_allergy_intolerance',
                        'id_col' => 'id_allergy_intolerance',
                        'keys'   => [
                            'no_rawat'      => $noRawat,
                            'tgl_perawatan' => $row['tgl_perawatan'],
                            'jam_rawat'     => $row['jam_rawat'],
                            'status'        => $status,
                        ],
                    ], $payload, $ops);
                }
            } catch (\Throwable $e) {
                $this->log->debug("[ADAPTER] Allergy {$table} skipped for {$noRawat}: " . $e->getMessage());
            }
        }
    }

    private function collectCarePlans(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        foreach (['Ralan' => 'pemeriksaan_ralan', 'Ranap' => 'pemeriksaan_ranap'] as $status => $table) {
            try {
                $stmt = $this->mysql->prepare("
                    SELECT pr.no_rawat, pr.rtl, pr.tgl_perawatan, pr.jam_rawat,
                           pg.nama AS nama, sse.id_encounter, IFNULL(ssc.id_careplan, '') AS id_careplan
                    FROM {$table} pr
                    LEFT JOIN pegawai pg ON pg.nik = pr.nip
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                    LEFT JOIN satu_sehat_careplan ssc ON ssc.no_rawat = pr.no_rawat
                        AND ssc.tgl_perawatan = pr.tgl_perawatan
                        AND ssc.jam_rawat = pr.jam_rawat
                        AND ssc.status = ?
                    WHERE pr.no_rawat = ? AND pr.rtl IS NOT NULL AND pr.rtl != ''
                ");
                $stmt->execute([$status, $noRawat]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $ctx = array_merge($visit, $row, ['status' => $status]);
                    $existingId = trim((string) ($row['id_careplan'] ?? ''));
                    $payload = SatuSehatPayloadBuilder::carePlan($this->config->orgId, $ctx, $idPasien, $idDokter, $existingId);
                    $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam_rawat']}|{$status}";
                    $routeItem('CarePlan', $localKey, $existingId, [
                        'table'  => 'satu_sehat_careplan',
                        'id_col' => 'id_careplan',
                        'keys'   => [
                            'no_rawat'      => $noRawat,
                            'tgl_perawatan' => $row['tgl_perawatan'],
                            'jam_rawat'     => $row['jam_rawat'],
                            'status'        => $status,
                        ],
                    ], $payload, null);
                }
            } catch (\Throwable $e) {
                $this->log->debug("[ADAPTER] CarePlan {$table} skipped for {$noRawat}: " . $e->getMessage());
            }
        }
    }

    private function collectClinicalImpressions(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        foreach (['Ralan' => 'pemeriksaan_ralan', 'Ranap' => 'pemeriksaan_ranap'] as $status => $table) {
            try {
                $stmt = $this->mysql->prepare("
                    SELECT pem.no_rawat, CONCAT(pem.keluhan, ', ', pem.pemeriksaan) AS keluhan_pemeriksaan,
                           pem.penilaian, pem.tgl_perawatan, pem.jam_rawat,
                           peg.nama AS nm_praktisi, peg.no_ktp AS nik_praktisi,
                           sse.id_encounter,
                           COALESCE(ssc.kd_penyakit, dp.kd_penyakit, '') AS kd_penyakit,
                           COALESCE(py.nm_penyakit, '') AS nm_penyakit,
                           COALESCE(ssc.id_condition, '') AS id_condition,
                           IFNULL(ssci.id_clinicalimpression, '') AS id_clinicalimpression
                    FROM {$table} pem
                    INNER JOIN pegawai peg ON pem.nip = peg.nik
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pem.no_rawat
                    LEFT JOIN satu_sehat_condition ssc ON ssc.no_rawat = pem.no_rawat AND ssc.status = ?
                    LEFT JOIN diagnosa_pasien dp ON dp.no_rawat = pem.no_rawat AND dp.status = ? AND dp.prioritas = 1
                    LEFT JOIN penyakit py ON py.kd_penyakit = COALESCE(ssc.kd_penyakit, dp.kd_penyakit)
                    LEFT JOIN satu_sehat_clinicalimpression ssci ON ssci.no_rawat = pem.no_rawat
                        AND ssci.tgl_perawatan = pem.tgl_perawatan
                        AND ssci.jam_rawat = pem.jam_rawat
                        AND ssci.status = ?
                    WHERE pem.no_rawat = ? AND pem.penilaian <> ''
                ");
                $stmt->execute([$status, $status, $status, $noRawat]);
                foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    if (trim((string) ($row['kd_penyakit'] ?? '')) === '') {
                        continue;
                    }
                    $ctx = array_merge($visit, $row, ['status' => $status, 'status_lanjut' => $status]);
                    $existingId = trim((string) ($row['id_clinicalimpression'] ?? ''));
                    $payload = SatuSehatPayloadBuilder::clinicalImpression($ctx, $idPasien, $idDokter, $existingId);
                    $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam_rawat']}|{$status}";
                    $routeItem('ClinicalImpression', $localKey, $existingId, [
                        'table'  => 'satu_sehat_clinicalimpression',
                        'id_col' => 'id_clinicalimpression',
                        'keys'   => [
                            'no_rawat'      => $noRawat,
                            'tgl_perawatan' => $row['tgl_perawatan'],
                            'jam_rawat'     => $row['jam_rawat'],
                            'status'        => $status,
                        ],
                    ], $payload, null);
                }
            } catch (\Throwable $e) {
                $this->log->debug("[ADAPTER] ClinicalImpression {$table} skipped for {$noRawat}: " . $e->getMessage());
            }
        }
    }

    private function collectImmunizations(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT smv.vaksin_code, smv.vaksin_system, smv.kode_brng, smv.vaksin_display,
                       smv.route_code, smv.route_system, smv.route_display,
                       smv.dose_quantity_code, smv.dose_quantity_system, smv.dose_quantity_unit,
                       dpo.no_batch, dpo.tgl_perawatan, dpo.jam, dpo.jml,
                       IFNULL(ap.aturan, '') AS aturan, sml.id_lokasi_satusehat, pol.nm_poli,
                       pg.nama, dpo.no_faktur, IFNULL(db.tgl_kadaluarsa, '') AS tgl_kadaluarsa,
                       sse.id_encounter, IFNULL(ssi.id_immunization, '') AS id_immunization
                FROM detail_pemberian_obat dpo
                JOIN reg_periksa rp ON rp.no_rawat = dpo.no_rawat
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = rp.no_rawat
                INNER JOIN satu_sehat_mapping_vaksin smv ON smv.kode_brng = dpo.kode_brng
                LEFT JOIN aturan_pakai ap ON ap.tgl_perawatan = dpo.tgl_perawatan AND ap.jam = dpo.jam AND ap.no_rawat = dpo.no_rawat AND ap.kode_brng = dpo.kode_brng
                LEFT JOIN satu_sehat_mapping_lokasi_ralan sml ON sml.kd_poli = rp.kd_poli
                LEFT JOIN poliklinik pol ON pol.kd_poli = rp.kd_poli
                LEFT JOIN pegawai pg ON pg.nik = rp.kd_dokter
                LEFT JOIN data_batch db ON db.no_batch = dpo.no_batch AND db.kode_brng = dpo.kode_brng AND db.no_faktur = dpo.no_faktur
                LEFT JOIN satu_sehat_immunization ssi ON ssi.no_rawat = dpo.no_rawat
                    AND ssi.tgl_perawatan = dpo.tgl_perawatan AND ssi.jam = dpo.jam
                    AND ssi.kode_brng = dpo.kode_brng AND ssi.no_batch = dpo.no_batch AND ssi.no_faktur = dpo.no_faktur
                WHERE dpo.no_rawat = ? AND dpo.no_batch <> ''
            ");
            $stmt->execute([$noRawat]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ctx = array_merge($visit, $row, ['status_rawat' => 'Ralan']);
                $existingId = trim((string) ($row['id_immunization'] ?? ''));
                $payload = SatuSehatPayloadBuilder::immunization(
                    $ctx,
                    $idPasien,
                    $idDokter,
                    $existingId,
                    $this->config->immunizationExpirationMode,
                    $this->config->immunizationFallbackMonths
                );
                if ($payload === null) {
                    continue;
                }
                $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam']}|{$row['kode_brng']}|{$row['no_batch']}|{$row['no_faktur']}";
                $routeItem('Immunization', $localKey, $existingId, [
                    'table'  => 'satu_sehat_immunization',
                    'id_col' => 'id_immunization',
                    'keys'   => [
                        'no_rawat'      => $noRawat,
                        'tgl_perawatan' => $row['tgl_perawatan'],
                        'jam'           => $row['jam'],
                        'kode_brng'     => $row['kode_brng'],
                        'no_batch'      => $row['no_batch'],
                        'no_faktur'     => $row['no_faktur'],
                    ],
                ], $payload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Immunization skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectMedicationFamily(
        array $visit,
        string $idPasien,
        string $idDokter,
        array &$existingParentIds,
        callable $routeItem
    ): void {
        $noRawat = $visit['no_rawat'];
        try {
            $stmtMed = $this->mysql->prepare("
                SELECT ssmo.obat_code, ssmo.obat_system, db.status,
                       ssmo.kode_brng, ssmo.obat_display, ssmo.form_code,
                       ssmo.form_system, ssmo.form_display,
                       IFNULL(ssm.id_medication, '') AS id_medication
                FROM resep_obat ro
                JOIN resep_dokter rd ON rd.no_resep = ro.no_resep
                INNER JOIN satu_sehat_mapping_obat ssmo ON ssmo.kode_brng = rd.kode_brng
                INNER JOIN databarang db ON db.kode_brng = ssmo.kode_brng
                LEFT JOIN satu_sehat_medication ssm ON ssm.kode_brng = ssmo.kode_brng
                WHERE ro.no_rawat = ?
                GROUP BY ssmo.kode_brng
            ");
            $stmtMed->execute([$noRawat]);
            foreach ($stmtMed->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existingId = trim((string) ($row['id_medication'] ?? ''));
                $payload = SatuSehatPayloadBuilder::medication($this->config->orgId, $row, $existingId ?: null);
                $routeItem('Medication', (string) $row['kode_brng'], $existingId, [
                    'table'  => 'satu_sehat_medication',
                    'id_col' => 'id_medication',
                    'keys'   => ['kode_brng' => $row['kode_brng']],
                ], $payload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Medication skipped for {$noRawat}: " . $e->getMessage());
        }

        // MedicationRequest & MedicationStatement (regular + racikan)
        try {
            $stmtReg = $this->mysql->prepare("
                SELECT ro.kd_dokter, sse.id_encounter,
                       ssmo.obat_code, ssmo.obat_system, ssmo.obat_display,
                       ssmo.form_code, ssmo.form_system, ssmo.form_display,
                       ssmo.route_code, ssmo.route_system, ssmo.route_display,
                       ssmo.denominator_code, ssmo.denominator_system,
                       rd.kode_brng, ro.tgl_peresepan, ro.jam_peresepan,
                       rd.jml, rd.aturan_pakai, rd.no_resep, '' AS no_racik,
                       ssm.id_medication,
                       IFNULL(ssmr.id_medicationrequest, '') AS id_medicationrequest,
                       IFNULL(ssms.id_medicationstatement, '') AS id_medicationstatement,
                       peg.nama AS nama, '0' AS is_racikan
                FROM resep_obat ro
                INNER JOIN resep_dokter rd ON rd.no_resep = ro.no_resep
                LEFT JOIN pegawai peg ON peg.nik = ro.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = ro.no_rawat
                INNER JOIN satu_sehat_mapping_obat ssmo ON ssmo.kode_brng = rd.kode_brng
                LEFT JOIN satu_sehat_medication ssm ON ssm.kode_brng = rd.kode_brng
                LEFT JOIN satu_sehat_medicationrequest ssmr ON ssmr.no_resep = rd.no_resep AND ssmr.kode_brng = rd.kode_brng
                LEFT JOIN satu_sehat_medicationstatement ssms ON ssms.no_resep = rd.no_resep AND ssms.kode_brng = rd.kode_brng
                WHERE ro.no_rawat = ?
            ");
            $stmtReg->execute([$noRawat]);
            $regRows = $stmtReg->fetchAll(PDO::FETCH_ASSOC);

            $stmtRac = $this->mysql->prepare("
                SELECT ro.kd_dokter, sse.id_encounter,
                       ssmo.obat_code, ssmo.obat_system, ssmo.obat_display,
                       ssmo.form_code, ssmo.form_system, ssmo.form_display,
                       ssmo.route_code, ssmo.route_system, ssmo.route_display,
                       ssmo.denominator_code, ssmo.denominator_system,
                       rdrd.kode_brng, ro.tgl_peresepan, ro.jam_peresepan,
                       rdrd.jml, rdr.aturan_pakai, rdrd.no_resep, rdrd.no_racik,
                       ssm.id_medication,
                       IFNULL(ssmrr.id_medicationrequest, '') AS id_medicationrequest,
                       IFNULL(ssmsr.id_medicationstatement, '') AS id_medicationstatement,
                       peg.nama AS nama, '1' AS is_racikan
                FROM resep_obat ro
                INNER JOIN resep_dokter_racikan rdr ON rdr.no_resep = ro.no_resep
                INNER JOIN resep_dokter_racikan_detail rdrd ON rdrd.no_resep = rdr.no_resep AND rdrd.no_racik = rdr.no_racik
                LEFT JOIN pegawai peg ON peg.nik = ro.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = ro.no_rawat
                INNER JOIN satu_sehat_mapping_obat ssmo ON ssmo.kode_brng = rdrd.kode_brng
                LEFT JOIN satu_sehat_medication ssm ON ssm.kode_brng = rdrd.kode_brng
                LEFT JOIN satu_sehat_medicationrequest_racikan ssmrr ON ssmrr.no_resep = rdrd.no_resep AND ssmrr.kode_brng = rdrd.kode_brng AND ssmrr.no_racik = rdrd.no_racik
                LEFT JOIN satu_sehat_medicationstatement_racikan ssmsr ON ssmsr.no_resep = rdrd.no_resep AND ssmsr.kode_brng = rdrd.kode_brng AND ssmsr.no_racik = rdrd.no_racik
                WHERE ro.no_rawat = ?
            ");
            $stmtRac->execute([$noRawat]);
            $racRows = $stmtRac->fetchAll(PDO::FETCH_ASSOC);

            $seq = [];
            $emittedMedReqKeys = [];
            foreach (array_merge($regRows, $racRows) as $row) {
                $resepKey = (string) ($row['no_resep'] ?? '');
                $seq[$resepKey] = ($seq[$resepKey] ?? 0) + 1;
                $isRacikan = ((string) ($row['is_racikan'] ?? '0')) === '1';
                $ctx = array_merge($visit, $row, [
                    'is_racikan'            => $isRacikan,
                    'prescription_item_seq' => $resepKey . '-' . $seq[$resepKey],
                ]);

                // MedicationRequest
                $mrId = trim((string) ($row['id_medicationrequest'] ?? ''));
                if ($mrId !== '' && $mrId !== '-') {
                    $existingParentIds['MedicationRequest'] = $mrId;
                }
                $mrPayload = SatuSehatPayloadBuilder::medicationRequest($this->config->orgId, $ctx, $idPasien, $idDokter, $mrId ?: null);
                $mrTable = $isRacikan ? 'satu_sehat_medicationrequest_racikan' : 'satu_sehat_medicationrequest';
                $mrKeys = $isRacikan
                    ? ['no_resep' => $row['no_resep'], 'kode_brng' => $row['kode_brng'], 'no_racik' => $row['no_racik']]
                    : ['no_resep' => $row['no_resep'], 'kode_brng' => $row['kode_brng']];
                $mrLocalKey = $isRacikan ? "{$row['no_resep']}|{$row['kode_brng']}|{$row['no_racik']}" : "{$row['no_resep']}|{$row['kode_brng']}";
                $emittedMedReqKeys["{$row['no_resep']}|{$row['kode_brng']}"] = $mrLocalKey;
                $routeItem('MedicationRequest', $mrLocalKey, $mrId, [
                    'table'  => $mrTable,
                    'id_col' => 'id_medicationrequest',
                    'keys'   => $mrKeys,
                ], $mrPayload, null);

                // MedicationStatement
                $msId = trim((string) ($row['id_medicationstatement'] ?? ''));
                $msPayload = SatuSehatPayloadBuilder::medicationStatement($this->config->orgId, $ctx, $idPasien, $msId ?: null);
                $msTable = $isRacikan ? 'satu_sehat_medicationstatement_racikan' : 'satu_sehat_medicationstatement';
                $routeItem('MedicationStatement', $mrLocalKey, $msId, [
                    'table'  => $msTable,
                    'id_col' => 'id_medicationstatement',
                    'keys'   => $mrKeys,
                ], $msPayload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] MedicationRequest/Statement skipped for {$noRawat}: " . $e->getMessage());
        }

        // MedicationDispense from detail_pemberian_obat
        try {
            $stmtDpo = $this->mysql->prepare("
                SELECT peg.nama, sse.id_encounter,
                       ssmo.obat_code, ssmo.obat_system, ssmo.obat_display,
                       ssmo.form_code, ssmo.form_system, ssmo.form_display,
                       ssmo.route_code, ssmo.route_system, ssmo.route_display,
                       ssmo.denominator_code, ssmo.denominator_system,
                       ssm.id_medication, ro.tgl_peresepan, ro.jam_peresepan,
                       dpo.kode_brng, dpo.jml, dpo.no_batch, dpo.no_faktur,
                       dpo.tgl_perawatan, dpo.jam, dpo.status AS status_pemberian,
                       ap.aturan, ro.no_resep,
                       IFNULL(ssml.id_lokasi_satusehat, '') AS id_lokasi_satusehat,
                       IFNULL(bm.nm_bangsal, '') AS nm_bangsal,
                       COALESCE(NULLIF(ssmr.id_medicationrequest, ''), NULLIF(ssmrr.id_medicationrequest, ''), '') AS id_medicationrequest,
                       IFNULL(ssmd.id_medicationdispanse, '') AS id_medicationdispense
                FROM resep_obat ro
                LEFT JOIN pegawai peg ON peg.nik = ro.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = ro.no_rawat
                INNER JOIN detail_pemberian_obat dpo ON dpo.no_rawat = ro.no_rawat
                    AND dpo.tgl_perawatan = ro.tgl_perawatan AND dpo.jam = ro.jam
                LEFT JOIN aturan_pakai ap ON ap.no_rawat = dpo.no_rawat AND ap.tgl_perawatan = dpo.tgl_perawatan AND ap.jam = dpo.jam AND ap.kode_brng = dpo.kode_brng
                INNER JOIN satu_sehat_mapping_obat ssmo ON ssmo.kode_brng = dpo.kode_brng
                LEFT JOIN satu_sehat_medication ssm ON ssm.kode_brng = ssmo.kode_brng
                LEFT JOIN bangsal bm ON bm.kd_bangsal = dpo.kd_bangsal
                LEFT JOIN satu_sehat_mapping_lokasi_depo_farmasi ssml ON ssml.kd_bangsal = bm.kd_bangsal
                LEFT JOIN satu_sehat_medicationrequest ssmr ON ssmr.no_resep = ro.no_resep AND ssmr.kode_brng = dpo.kode_brng
                LEFT JOIN (
                    SELECT no_resep, kode_brng, MAX(id_medicationrequest) AS id_medicationrequest
                    FROM satu_sehat_medicationrequest_racikan
                    GROUP BY no_resep, kode_brng
                ) ssmrr ON ssmrr.no_resep = ro.no_resep AND ssmrr.kode_brng = dpo.kode_brng
                LEFT JOIN satu_sehat_medicationdispense ssmd ON ssmd.no_rawat = dpo.no_rawat
                    AND ssmd.tgl_perawatan = dpo.tgl_perawatan AND ssmd.jam = dpo.jam
                    AND ssmd.kode_brng = dpo.kode_brng AND ssmd.no_batch = dpo.no_batch AND ssmd.no_faktur = dpo.no_faktur
                WHERE ro.no_rawat = ? AND dpo.status IN ('Ralan', 'Ranap')
                  AND (
                    EXISTS (SELECT 1 FROM resep_dokter rd WHERE rd.no_resep = ro.no_resep AND rd.kode_brng = dpo.kode_brng)
                    OR EXISTS (SELECT 1 FROM resep_dokter_racikan_detail rdrd WHERE rdrd.no_resep = ro.no_resep AND rdrd.kode_brng = dpo.kode_brng)
                  )
            ");
            $stmtDpo->execute([$noRawat]);
            foreach ($stmtDpo->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ctx = array_merge($visit, $row);
                $existingId = trim((string) ($row['id_medicationdispense'] ?? ''));
                $idMedReq = trim((string) ($row['id_medicationrequest'] ?? ''));
                if ($idMedReq === '' || $idMedReq === '-') {
                    $mrFallbackKey = $emittedMedReqKeys["{$row['no_resep']}|{$row['kode_brng']}"] ?? '';
                    if ($mrFallbackKey === '') {
                        $this->log->debug("[ADAPTER] {$noRawat}: Skipping MedicationDispense {$row['kode_brng']} without authorizingPrescription");
                        continue;
                    }
                    $idMedReq = 'ref:' . $mrFallbackKey;
                }
                $payload = SatuSehatPayloadBuilder::medicationDispense(
                    $this->config->orgId,
                    $ctx,
                    $idPasien,
                    $idDokter,
                    $idMedReq,
                    $existingId ?: null
                );
                $localKey = "{$noRawat}|{$row['tgl_perawatan']}|{$row['jam']}|{$row['kode_brng']}|{$row['no_batch']}|{$row['no_faktur']}";
                $routeItem('MedicationDispense', $localKey, $existingId, [
                    'table'  => 'satu_sehat_medicationdispense',
                    'id_col' => 'id_medicationdispanse',
                    'keys'   => [
                        'no_rawat'      => $noRawat,
                        'tgl_perawatan' => $row['tgl_perawatan'],
                        'jam'           => $row['jam'],
                        'kode_brng'     => $row['kode_brng'],
                        'no_batch'      => $row['no_batch'],
                        'no_faktur'     => $row['no_faktur'],
                    ],
                ], $payload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] MedicationDispense skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectLabAndRad(
        array $visit,
        string $idPasien,
        string $idDokter,
        array &$existingParentIds,
        callable $routeItem,
        array &$warnings
    ): void {
        $noRawat = $visit['no_rawat'];
        $labVariants = [
            'pk' => ['perm' => 'permintaan_lab', 'detail' => 'permintaan_detail_permintaan_lab', 'sr' => 'satu_sehat_servicerequest_lab', 'sp' => 'satu_sehat_specimen_lab', 'obs' => 'satu_sehat_observation_lab', 'dr' => 'satu_sehat_diagnosticreport_lab', 'map' => 'satu_sehat_mapping_lab'],
            'mb' => ['perm' => 'permintaan_labmb', 'detail' => 'permintaan_detail_permintaan_labmb', 'sr' => 'satu_sehat_servicerequest_lab_mb', 'sp' => 'satu_sehat_specimen_lab_mb', 'obs' => 'satu_sehat_observation_lab_mb', 'dr' => 'satu_sehat_diagnosticreport_lab_mb', 'map' => 'satu_sehat_mapping_lab'],
        ];

        foreach ($labVariants as $t) {
            try {
                // ServiceRequest
                $stSr = $this->mysql->prepare("
                    SELECT sse.id_encounter, pl.noorder, pl.tgl_permintaan, pl.jam_permintaan, pl.diagnosa_klinis,
                           tl.id_template, tl.Pemeriksaan, sml.code, sml.system, sml.display, peg.nama AS nm_dokter,
                           pdpl.kd_jenis_prw, IFNULL(sssl.id_servicerequest, '') AS id_servicerequest
                    FROM {$t['perm']} pl
                    INNER JOIN {$t['detail']} pdpl ON pdpl.noorder = pl.noorder
                    INNER JOIN template_laboratorium tl ON tl.id_template = pdpl.id_template
                    LEFT JOIN {$t['map']} sml ON sml.id_template = tl.id_template
                    LEFT JOIN reg_periksa rp ON rp.no_rawat = pl.no_rawat
                    LEFT JOIN pegawai peg ON peg.nik = rp.kd_dokter
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pl.no_rawat
                    LEFT JOIN {$t['sr']} sssl ON sssl.noorder = pdpl.noorder AND sssl.id_template = pdpl.id_template AND sssl.kd_jenis_prw = pdpl.kd_jenis_prw
                    WHERE pl.no_rawat = ? AND sml.code IS NOT NULL
                ");
                $stSr->execute([$noRawat]);
                foreach ($stSr->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $srId = trim((string) ($row['id_servicerequest'] ?? ''));
                    if ($srId !== '' && $srId !== '-') {
                        $existingParentIds['ServiceRequest'] = $srId;
                    }
                    $ctx = array_merge($visit, $row);
                    $p = SatuSehatPayloadBuilder::serviceRequestLab($ctx, $idPasien, $idDokter, $this->config->orgId, $srId);
                    $lk = "{$row['noorder']}|{$row['kd_jenis_prw']}|{$row['id_template']}";
                    $routeItem('ServiceRequest', $lk, $srId, [
                        'table' => $t['sr'], 'id_col' => 'id_servicerequest',
                        'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw'], 'id_template' => $row['id_template']],
                    ], $p, null);
                }

                // Specimen
                $stSp = $this->mysql->prepare("
                    SELECT pl.noorder, pl.tgl_sampel, pl.jam_sampel, tl.Pemeriksaan,
                           sml.sampel_code, sml.sampel_system, sml.sampel_display,
                           pdpl.id_template, IFNULL(sssl.id_servicerequest, '') AS id_servicerequest,
                           pdpl.kd_jenis_prw, IFNULL(sssp.id_specimen, '') AS id_specimen
                    FROM {$t['perm']} pl
                    INNER JOIN {$t['detail']} pdpl ON pdpl.noorder = pl.noorder
                    INNER JOIN template_laboratorium tl ON tl.id_template = pdpl.id_template
                    LEFT JOIN {$t['map']} sml ON sml.id_template = tl.id_template
                    LEFT JOIN {$t['sr']} sssl ON sssl.noorder = pdpl.noorder AND sssl.id_template = pdpl.id_template AND sssl.kd_jenis_prw = pdpl.kd_jenis_prw
                    LEFT JOIN {$t['sp']} sssp ON sssp.noorder = pdpl.noorder AND sssp.id_template = pdpl.id_template AND sssp.kd_jenis_prw = pdpl.kd_jenis_prw
                    WHERE pl.no_rawat = ? AND sml.sampel_code IS NOT NULL
                ");
                $stSp->execute([$noRawat]);
                foreach ($stSp->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $spId = trim((string) ($row['id_specimen'] ?? ''));
                    $ctx = array_merge($visit, $row);
                    $p = SatuSehatPayloadBuilder::specimenLab($ctx, $idPasien, $this->config->orgId, $spId);
                    $lk = "{$row['noorder']}|{$row['kd_jenis_prw']}|{$row['id_template']}";
                    $routeItem('Specimen', $lk, $spId, [
                        'table' => $t['sp'], 'id_col' => 'id_specimen',
                        'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw'], 'id_template' => $row['id_template']],
                    ], $p, null);
                }

                // Observation
                $stOb = $this->mysql->prepare("
                    SELECT pl.noorder, pl.tgl_hasil, pl.jam_hasil, tl.Pemeriksaan, tl.satuan,
                           sml.code, sml.system, sml.display, dpl.nilai, dpl.nilai_rujukan, dpl.keterangan,
                           pdpl.id_template, IFNULL(sssp.id_specimen, '') AS id_specimen, pdpl.kd_jenis_prw,
                           peg.nama AS nm_dokter, sse.id_encounter, IFNULL(sso.id_observation, '') AS id_observation
                    FROM {$t['perm']} pl
                    INNER JOIN {$t['detail']} pdpl ON pdpl.noorder = pl.noorder
                    INNER JOIN template_laboratorium tl ON tl.id_template = pdpl.id_template
                    LEFT JOIN {$t['map']} sml ON sml.id_template = tl.id_template
                    LEFT JOIN {$t['sp']} sssp ON sssp.noorder = pdpl.noorder AND sssp.id_template = pdpl.id_template AND sssp.kd_jenis_prw = pdpl.kd_jenis_prw
                    INNER JOIN periksa_lab per ON per.no_rawat = pl.no_rawat AND per.tgl_periksa = pl.tgl_hasil AND per.jam = pl.jam_hasil AND per.kd_jenis_prw = pdpl.kd_jenis_prw
                    INNER JOIN detail_periksa_lab dpl ON dpl.no_rawat = per.no_rawat AND dpl.tgl_periksa = per.tgl_periksa AND dpl.jam = per.jam AND dpl.id_template = pdpl.id_template AND dpl.kd_jenis_prw = pdpl.kd_jenis_prw
                    LEFT JOIN pegawai peg ON peg.nik = per.kd_dokter
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pl.no_rawat
                    LEFT JOIN {$t['obs']} sso ON sso.noorder = pdpl.noorder AND sso.id_template = pdpl.id_template AND sso.kd_jenis_prw = pdpl.kd_jenis_prw
                    WHERE pl.no_rawat = ? AND sml.code IS NOT NULL
                ");
                $stOb->execute([$noRawat]);
                $emittedLabObsKeys = [];
                foreach ($stOb->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $obId = trim((string) ($row['id_observation'] ?? ''));
                    $ctx = array_merge($visit, $row);
                    $p = SatuSehatPayloadBuilder::observationLab($ctx, $idPasien, $idDokter, $this->config->orgId, $obId);
                    $lk = "{$row['noorder']}|{$row['kd_jenis_prw']}|{$row['id_template']}";
                    $emittedLabObsKeys[$lk] = true;
                    $routeItem('Observation', $lk, $obId, [
                        'table' => $t['obs'], 'id_col' => 'id_observation',
                        'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw'], 'id_template' => $row['id_template']],
                    ], $p, null);
                }

                // DiagnosticReport
                $stDr = $this->mysql->prepare("
                    SELECT pl.noorder, pl.tgl_hasil, pl.jam_hasil, pl.diagnosa_klinis,
                           tl.Pemeriksaan, sml.code, sml.system, sml.display, pdpl.id_template, pdpl.kd_jenis_prw,
                           IFNULL(sssr.id_servicerequest, '') AS id_servicerequest,
                           IFNULL(sssp.id_specimen, '') AS id_specimen,
                           IFNULL(sso.id_observation, '') AS id_observation,
                           skl.kesan, peg.nama AS nm_dokter, sse.id_encounter,
                           IFNULL(ssdr.id_diagnosticreport, '') AS id_diagnosticreport
                    FROM {$t['perm']} pl
                    INNER JOIN {$t['detail']} pdpl ON pdpl.noorder = pl.noorder
                    INNER JOIN template_laboratorium tl ON tl.id_template = pdpl.id_template
                    LEFT JOIN {$t['map']} sml ON sml.id_template = tl.id_template
                    LEFT JOIN {$t['sr']} sssr ON sssr.noorder = pdpl.noorder AND sssr.id_template = pdpl.id_template AND sssr.kd_jenis_prw = pdpl.kd_jenis_prw
                    LEFT JOIN {$t['sp']} sssp ON sssp.noorder = pdpl.noorder AND sssp.id_template = pdpl.id_template AND sssp.kd_jenis_prw = pdpl.kd_jenis_prw
                    INNER JOIN periksa_lab per ON per.no_rawat = pl.no_rawat AND per.tgl_periksa = pl.tgl_hasil AND per.jam = pl.jam_hasil AND per.kd_jenis_prw = pdpl.kd_jenis_prw
                    LEFT JOIN saran_kesan_lab skl ON per.no_rawat = skl.no_rawat AND per.tgl_periksa = skl.tgl_periksa AND per.jam = skl.jam
                    LEFT JOIN {$t['obs']} sso ON sso.noorder = pdpl.noorder AND sso.id_template = pdpl.id_template AND sso.kd_jenis_prw = pdpl.kd_jenis_prw
                    LEFT JOIN pegawai peg ON peg.nik = per.kd_dokter
                    LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pl.no_rawat
                    LEFT JOIN {$t['dr']} ssdr ON ssdr.noorder = pdpl.noorder AND ssdr.id_template = pdpl.id_template AND ssdr.kd_jenis_prw = pdpl.kd_jenis_prw
                    WHERE pl.no_rawat = ? AND sml.code IS NOT NULL
                ");
                $stDr->execute([$noRawat]);
                foreach ($stDr->fetchAll(PDO::FETCH_ASSOC) as $row) {
                    $lk = "{$row['noorder']}|{$row['kd_jenis_prw']}|{$row['id_template']}";
                    $obsRefId = trim((string) ($row['id_observation'] ?? ''));
                    if (($obsRefId === '' || $obsRefId === '-') && !isset($emittedLabObsKeys[$lk])) {
                        $warnings[] = "DiagnosticReport lab ({$lk}): Observation hasil belum ada";
                        continue;
                    }
                    $drId = trim((string) ($row['id_diagnosticreport'] ?? ''));
                    $ctx = array_merge($visit, $row);
                    $p = SatuSehatPayloadBuilder::diagnosticReportLab($ctx, $idPasien, $idDokter, $this->config->orgId, $drId);
                    $routeItem('DiagnosticReport', $lk, $drId, [
                        'table' => $t['dr'], 'id_col' => 'id_diagnosticreport',
                        'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw'], 'id_template' => $row['id_template']],
                    ], $p, null);
                }
            } catch (\Throwable $e) {
                $this->log->debug("[ADAPTER] Lab {$t['perm']} skipped for {$noRawat}: " . $e->getMessage());
            }
        }

        // Radiology (ServiceRequest, Specimen, Observation, DiagnosticReport)
        try {
            $stRadSr = $this->mysql->prepare("
                SELECT sse.id_encounter, pr.noorder, pr.tgl_permintaan, pr.jam_permintaan, pr.diagnosa_klinis,
                       ppr.kd_jenis_prw, jpr.nm_perawatan, smr.code, smr.system, smr.display, peg.nama AS nama,
                       IFNULL(ssr.id_servicerequest, '') AS id_servicerequest
                FROM permintaan_radiologi pr
                INNER JOIN permintaan_pemeriksaan_radiologi ppr ON ppr.noorder = pr.noorder
                INNER JOIN jns_perawatan_radiologi jpr ON jpr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_mapping_radiologi smr ON smr.kd_jenis_prw = jpr.kd_jenis_prw
                LEFT JOIN reg_periksa rp ON rp.no_rawat = pr.no_rawat
                LEFT JOIN pegawai peg ON peg.nik = rp.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                LEFT JOIN satu_sehat_servicerequest_radiologi ssr ON ssr.noorder = ppr.noorder AND ssr.kd_jenis_prw = ppr.kd_jenis_prw
                WHERE pr.no_rawat = ? AND smr.code IS NOT NULL
            ");
            $stRadSr->execute([$noRawat]);
            foreach ($stRadSr->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $srId = trim((string) ($row['id_servicerequest'] ?? ''));
                if ($srId !== '' && $srId !== '-') {
                    $existingParentIds['ServiceRequest'] = $srId;
                }
                $ctx = array_merge($visit, $row);
                $p = SatuSehatPayloadBuilder::serviceRequestRadiologi($ctx, $idPasien, $idDokter, $this->config->orgId, $srId);
                $lk = "rad|{$row['noorder']}|{$row['kd_jenis_prw']}";
                $routeItem('ServiceRequest', $lk, $srId, [
                    'table' => 'satu_sehat_servicerequest_radiologi', 'id_col' => 'id_servicerequest',
                    'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw']],
                ], $p, null);
            }

            $stRadSp = $this->mysql->prepare("
                SELECT pr.noorder, pr.tgl_sampel, pr.jam_sampel, jpr.nm_perawatan,
                       smr.sampel_code, smr.sampel_system, smr.sampel_display,
                       ppr.kd_jenis_prw, IFNULL(ssr.id_servicerequest, '') AS id_servicerequest,
                       IFNULL(sssp.id_specimen, '') AS id_specimen
                FROM permintaan_radiologi pr
                INNER JOIN permintaan_pemeriksaan_radiologi ppr ON ppr.noorder = pr.noorder
                INNER JOIN jns_perawatan_radiologi jpr ON jpr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_mapping_radiologi smr ON smr.kd_jenis_prw = jpr.kd_jenis_prw
                LEFT JOIN satu_sehat_servicerequest_radiologi ssr ON ssr.noorder = ppr.noorder AND ssr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_specimen_radiologi sssp ON sssp.noorder = ppr.noorder AND sssp.kd_jenis_prw = ppr.kd_jenis_prw
                WHERE pr.no_rawat = ? AND smr.sampel_code IS NOT NULL
            ");
            $stRadSp->execute([$noRawat]);
            foreach ($stRadSp->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $spId = trim((string) ($row['id_specimen'] ?? ''));
                $ctx = array_merge($visit, $row);
                $p = SatuSehatPayloadBuilder::specimenRadiologi($ctx, $idPasien, $this->config->orgId, $spId);
                $lk = "rad|{$row['noorder']}|{$row['kd_jenis_prw']}";
                $routeItem('Specimen', $lk, $spId, [
                    'table' => 'satu_sehat_specimen_radiologi', 'id_col' => 'id_specimen',
                    'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw']],
                ], $p, null);
            }

            $stRadObs = $this->mysql->prepare("
                SELECT pr.noorder, pr.tgl_hasil, pr.jam_hasil, jpr.nm_perawatan,
                       smr.code, smr.system, smr.display,
                       smr.sampel_code, smr.sampel_system, smr.sampel_display,
                       hr.hasil, ppr.kd_jenis_prw,
                       IFNULL(ssr.id_servicerequest, '') AS id_servicerequest,
                       IFNULL(sssp.id_specimen, '') AS id_specimen,
                       peg.nama AS nm_dokter, sse.id_encounter,
                       IFNULL(ssi.id_imaging, '') AS id_imaging,
                       IFNULL(sso.id_observation, '') AS id_observation
                FROM permintaan_radiologi pr
                INNER JOIN permintaan_pemeriksaan_radiologi ppr ON ppr.noorder = pr.noorder
                INNER JOIN jns_perawatan_radiologi jpr ON jpr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_mapping_radiologi smr ON smr.kd_jenis_prw = jpr.kd_jenis_prw
                LEFT JOIN satu_sehat_servicerequest_radiologi ssr ON ssr.noorder = ppr.noorder AND ssr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_specimen_radiologi sssp ON sssp.noorder = ppr.noorder AND sssp.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_imagingstudy_radiologi ssi ON ssi.noorder = ppr.noorder AND ssi.kd_jenis_prw = ppr.kd_jenis_prw
                INNER JOIN periksa_radiologi prad ON prad.no_rawat = pr.no_rawat AND prad.tgl_periksa = pr.tgl_hasil AND prad.jam = pr.jam_hasil AND prad.kd_jenis_prw = ppr.kd_jenis_prw
                INNER JOIN hasil_radiologi hr ON prad.no_rawat = hr.no_rawat AND prad.tgl_periksa = hr.tgl_periksa AND prad.jam = hr.jam
                LEFT JOIN pegawai peg ON peg.nik = prad.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                LEFT JOIN satu_sehat_observation_radiologi sso ON sso.noorder = ppr.noorder AND sso.kd_jenis_prw = ppr.kd_jenis_prw
                WHERE pr.no_rawat = ? AND smr.code IS NOT NULL
            ");
            $stRadObs->execute([$noRawat]);
            foreach ($stRadObs->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $imgId = trim((string) ($row['id_imaging'] ?? ''));
                if ($imgId === '' || $imgId === '-') {
                    $warnings[] = "Observation radiologi ({$row['noorder']}/{$row['kd_jenis_prw']}): ImagingStudy belum ada";
                    continue;
                }
                $obId = trim((string) ($row['id_observation'] ?? ''));
                $ctx = array_merge($visit, $row);
                $p = SatuSehatPayloadBuilder::observationRadiologi($ctx, $idPasien, $idDokter, $this->config->orgId, $obId);
                $lk = "rad|{$row['noorder']}|{$row['kd_jenis_prw']}";
                $routeItem('Observation', $lk, $obId, [
                    'table' => 'satu_sehat_observation_radiologi', 'id_col' => 'id_observation',
                    'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw']],
                ], $p, null);
            }

            $stRadDr = $this->mysql->prepare("
                SELECT pr.noorder, pr.tgl_hasil, pr.jam_hasil, pr.diagnosa_klinis,
                       jpr.nm_perawatan, IFNULL(smr.code,'') AS code, IFNULL(smr.system,'') AS system, IFNULL(smr.display,'') AS display,
                       ppr.kd_jenis_prw, IFNULL(ssr.id_servicerequest,'') AS id_servicerequest,
                       IFNULL(sssp.id_specimen,'') AS id_specimen, IFNULL(sso.id_observation,'') AS id_observation,
                       IFNULL(ssi.id_imaging, '') AS id_imaging,
                       hr.hasil, peg.nama AS nama, sse.id_encounter,
                       IFNULL(ssdr.id_diagnosticreport, '') AS id_diagnosticreport
                FROM permintaan_radiologi pr
                INNER JOIN permintaan_pemeriksaan_radiologi ppr ON ppr.noorder = pr.noorder
                INNER JOIN jns_perawatan_radiologi jpr ON jpr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_mapping_radiologi smr ON smr.kd_jenis_prw = jpr.kd_jenis_prw
                LEFT JOIN satu_sehat_servicerequest_radiologi ssr ON ssr.noorder = ppr.noorder AND ssr.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_specimen_radiologi sssp ON sssp.noorder = ppr.noorder AND sssp.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN satu_sehat_imagingstudy_radiologi ssi ON ssi.noorder = ppr.noorder AND ssi.kd_jenis_prw = ppr.kd_jenis_prw
                INNER JOIN periksa_radiologi prad ON prad.no_rawat = pr.no_rawat AND prad.tgl_periksa = pr.tgl_hasil AND prad.jam = pr.jam_hasil AND prad.kd_jenis_prw = ppr.kd_jenis_prw
                INNER JOIN hasil_radiologi hr ON prad.no_rawat = hr.no_rawat AND prad.tgl_periksa = hr.tgl_periksa AND prad.jam = hr.jam
                LEFT JOIN satu_sehat_observation_radiologi sso ON sso.noorder = ppr.noorder AND sso.kd_jenis_prw = ppr.kd_jenis_prw
                LEFT JOIN pegawai peg ON peg.nik = prad.kd_dokter
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = pr.no_rawat
                LEFT JOIN satu_sehat_diagnosticreport_radiologi ssdr ON ssdr.noorder = ppr.noorder AND ssdr.kd_jenis_prw = ppr.kd_jenis_prw
                WHERE pr.no_rawat = ?
            ");
            $stRadDr->execute([$noRawat]);
            foreach ($stRadDr->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $imgId = trim((string) ($row['id_imaging'] ?? ''));
                if ($imgId === '' || $imgId === '-') {
                    $warnings[] = "DiagnosticReport radiologi ({$row['noorder']}/{$row['kd_jenis_prw']}): ImagingStudy belum ada";
                    continue;
                }
                $drId = trim((string) ($row['id_diagnosticreport'] ?? ''));
                $ctx = array_merge($visit, $row);
                $p = SatuSehatPayloadBuilder::diagnosticReportRadiologi($ctx, $idPasien, $idDokter, $this->config->orgId, $drId);
                $lk = "rad|{$row['noorder']}|{$row['kd_jenis_prw']}";
                $routeItem('DiagnosticReport', $lk, $drId, [
                    'table' => 'satu_sehat_diagnosticreport_radiologi', 'id_col' => 'id_diagnosticreport',
                    'keys'  => ['noorder' => $row['noorder'], 'kd_jenis_prw' => $row['kd_jenis_prw']],
                ], $p, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Rad skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectNutritionOrders(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT ca.no_rawat, ca.tanggal AS tanggal_adime, ca.intervensi, ca.instruksi, ca.diagnosis,
                       COALESCE(pg_gizi.no_ktp, '') AS ktppraktisi,
                       IFNULL(ssn.id_nutritionorder, '') AS id_nutritionorder,
                       sse.id_encounter,
                       d.nama_diet
                FROM catatan_adime_gizi ca
                LEFT JOIN pegawai pg_gizi ON ca.nip = pg_gizi.nik
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = ca.no_rawat
                LEFT JOIN satu_sehat_nutritionorder ssn ON ssn.no_rawat = ca.no_rawat AND ssn.tanggal = ca.tanggal
                LEFT JOIN detail_beri_diet dbd ON dbd.no_rawat = ca.no_rawat AND dbd.tanggal = DATE(ca.tanggal)
                LEFT JOIN diet d ON dbd.kd_diet = d.kd_diet
                WHERE ca.no_rawat = ?
            ");
            $stmt->execute([$noRawat]);
            $grouped = [];
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = (string) ($r['tanggal_adime'] ?? '');
                if (!isset($grouped[$k])) {
                    $grouped[$k] = $r;
                    $grouped[$k]['_diets'] = [];
                }
                $dn = trim((string) ($r['nama_diet'] ?? ''));
                if ($dn !== '') {
                    $grouped[$k]['_diets'][$dn] = true;
                }
            }
            foreach ($grouped as $row) {
                $row['nama_diet'] = implode('; ', array_keys($row['_diets']));
                unset($row['_diets']);
                $ctx = array_merge($visit, $row);
                $idPraktisi = PlaybookHelper::resolvePractitionerId($this->db, $row['ktppraktisi'] ?? '', $idDokter);
                $existingId = trim((string) ($row['id_nutritionorder'] ?? ''));
                $payload = SatuSehatPayloadBuilder::nutritionOrder(
                    $this->config->orgId,
                    $ctx,
                    $idPasien,
                    $idPraktisi,
                    $existingId
                );
                if (!is_array($payload)) {
                    continue;
                }
                $lk = "nutrition|{$noRawat}|{$row['tanggal_adime']}";
                $routeItem('NutritionOrder', $lk, $existingId, [
                    'table'  => 'satu_sehat_nutritionorder',
                    'id_col' => 'id_nutritionorder',
                    'keys'   => ['no_rawat' => $noRawat, 'tanggal' => $row['tanggal_adime']],
                ], $payload, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] NutritionOrder skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectQuestionnaireResponses(array $visit, string $idPasien, string $idDokter, callable $routeItem): void
    {
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT tf.*, ro.tgl_peresepan, ro.jam_peresepan, sse.id_encounter,
                       IFNULL(ssqr.id_questionresponse, '') AS id_questionresponse
                FROM resep_obat ro
                INNER JOIN telaah_farmasi tf ON tf.no_resep = ro.no_resep
                LEFT JOIN satu_sehat_encounter sse ON sse.no_rawat = ro.no_rawat
                LEFT JOIN satu_sehat_questionresponse_telaah_farmasi ssqr ON ssqr.no_resep = ro.no_resep
                WHERE ro.no_rawat = ?
            ");
            $stmt->execute([$noRawat]);
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $ctx = array_merge($visit, $row, ['nama' => $visit['nm_pasien'] ?? '']);
                $existingId = trim((string) ($row['id_questionresponse'] ?? ''));
                $p = SatuSehatPayloadBuilder::questionnaireResponse($ctx, $idPasien, $idDokter, $existingId);
                $routeItem('QuestionnaireResponse', (string) $row['no_resep'], $existingId, [
                    'table'  => 'satu_sehat_questionresponse_telaah_farmasi',
                    'id_col' => 'id_questionresponse',
                    'keys'   => ['no_resep' => $row['no_resep']],
                ], $p, null);
            }
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] QuestionnaireResponse skipped for {$noRawat}: " . $e->getMessage());
        }
    }

    private function collectComposition(
        array $visit,
        string $idPasien,
        string $idDokter,
        array $createItems,
        callable $routeItem
    ): void {
        if (empty($visit['tgl_keluar'])) {
            return;
        }
        $noRawat = $visit['no_rawat'];
        try {
            $stmt = $this->mysql->prepare("
                SELECT IFNULL(id_composition, '') AS id_composition
                FROM satu_sehat_composition WHERE no_rawat = ? LIMIT 1
            ");
            $stmt->execute([$noRawat]);
            $existingId = trim((string) ($stmt->fetchColumn() ?: ''));

            // Only emit Composition if Encounter already exists or is being created
            $encId = trim((string) ($visit['id_encounter'] ?? ''));
            $hasEncInCreate = false;
            foreach ($createItems as $ci) {
                if (($ci['resource_type'] ?? '') === 'Encounter') {
                    $hasEncInCreate = true;
                    break;
                }
            }
            if ($encId === '' && !$hasEncInCreate) {
                return;
            }

            $payload = SatuSehatPayloadBuilder::composition(
                $this->config->orgId,
                $visit,
                $idPasien,
                $idDokter,
                $encId,
                [],
                $existingId,
                'final'
            );
            if (class_exists('ResumeMedisModule')) {
                $payload = ResumeMedisModule::enrichCompositionPayload($this->mysql, $noRawat, $payload);
            }
            $routeItem('Composition', $noRawat, $existingId, [
                'table'  => 'satu_sehat_composition',
                'id_col' => 'id_composition',
                'keys'   => ['no_rawat' => $noRawat],
            ], $payload, null);
        } catch (\Throwable $e) {
            $this->log->debug("[ADAPTER] Composition skipped for {$noRawat}: " . $e->getMessage());
        }
    }
}
