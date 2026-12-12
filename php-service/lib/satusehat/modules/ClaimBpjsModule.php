<?php

declare(strict_types=1);

/**
 * ClaimBpjsModule — 26. Use Case Modul Klaim BPJS-K.
 *
 * Maps `siknu` tables:
 *  - bridging_sep (36.5k+ rows in 2026) -> Coverage (PUBLICPOL) + Account (PBILLACCT)
 *  - billing (filtering out subtotal/header status='-' rows) -> ChargeItem (up to 40 lines) + Invoice
 */
final class ClaimBpjsModule implements PlaybookModuleInterface
{
    /** Default BPJS Kesehatan Organization IHS ID in SATUSEHAT */
    public const BPJS_ORG_ID = '100001596';

    private \PDO $mysql;
    private \SatuSehatConfig $config;
    private \OrchestratorStateStore $stateStore;

    public function __construct(
        \PDO $mysql,
        \SatuSehatConfig $config,
        \OrchestratorStateStore $stateStore
    ) {
        $this->mysql = $mysql;
        $this->config = $config;
        $this->stateStore = $stateStore;
    }

    public function moduleKey(): string
    {
        return 'claim_bpjs';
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

        $stSep = $this->mysql->prepare("SELECT * FROM bridging_sep WHERE no_rawat = ? ORDER BY tglsep DESC LIMIT 1");
        $stSep->execute([$noRawat]);
        $sep = $stSep->fetch(\PDO::FETCH_ASSOC);
        if (!$sep) {
            return;
        }

        $noKartu = trim((string) ($sep['no_kartu'] ?? ''));
        $noSep = trim((string) ($sep['no_sep'] ?? ''));
        if ($noKartu === '' || $noSep === '') {
            return;
        }

        // 1. Coverage (BPJS Kesehatan membership)
        $covKey = "{$noRawat}|coverage|{$noSep}";
        $covId = $this->stateStore->getModuleResourceId($this->moduleKey(), $covKey);
        $kelas = trim((string) ($sep['klsrawat'] ?? '3')) ?: '3';
        $coverage = [
            'resourceType' => 'Coverage',
            'identifier'   => [[
                'system' => 'https://sys-ids.kemkes.go.id/insurance-subscriber/' . self::BPJS_ORG_ID,
                'value'  => $noKartu,
            ]],
            'status' => 'active',
            'type'   => [
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/v3-ActCode',
                    'code'    => 'PUBLICPOL',
                    'display' => 'public healthcare',
                ]],
            ],
            'subscriberId' => $noKartu,
            'beneficiary'  => ['reference' => "Patient/{$idPasien}"],
            'payor'        => [['reference' => 'Organization/' . self::BPJS_ORG_ID, 'display' => 'BPJS Kesehatan']],
            'class'        => [[
                'type'  => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/coverage-class', 'code' => 'class', 'display' => 'Class']]],
                'value' => $kelas,
                'name'  => "Kelas {$kelas}",
            ]],
        ];
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Coverage', 'Coverage', $covKey, $coverage);
        $covRef = $covId ? "Coverage/{$covId}" : "Coverage/ref:{$covKey}";

        // 2. Account (Patient billing account linked to Coverage)
        $accKey = "{$noRawat}|account|{$noSep}";
        $accId = $this->stateStore->getModuleResourceId($this->moduleKey(), $accKey);
        $startIso = PlaybookHelper::toUtcIso(($visit['tgl_registrasi'] ?? '') . ' ' . ($visit['jam_reg'] ?? '00:00:00'));
        $endIso = !empty($visit['tgl_keluar'])
            ? PlaybookHelper::toUtcIso(($visit['waktu_pulang'] ?? ($visit['tgl_keluar'] . ' 23:59:59')), $visit['tgl_registrasi'] ?? null)
            : $startIso;
        if ($endIso < $startIso) {
            $endIso = $startIso;
        }
        $account = [
            'resourceType'  => 'Account',
            'status'        => 'active',
            'type'          => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-ActCode', 'code' => 'PBILLACCT', 'display' => 'patient billing account']], 'text' => 'patient'],
            'name'          => "Akun Billing {$noRawat} ({$noSep})",
            'subject'       => [['reference' => "Patient/{$idPasien}", 'display' => $patientName]],
            'servicePeriod' => ['start' => $startIso, 'end' => $endIso],
            'coverage'      => [['coverage' => ['reference' => $covRef], 'priority' => 1]],
            'owner'         => ['reference' => "Organization/{$this->config->orgId}"],
        ];
        PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Account', 'Account', $accKey, $account);
        $accRef = $accId ? "Account/{$accId}" : "Account/ref:{$accKey}";

        // Only emit ChargeItems & Invoice once visit is discharged / billed
        if (empty($visit['tgl_keluar'])) {
            return;
        }

        // 3. ChargeItems from `billing` (billable positive rows only; exclude headers/totals)
        $stBill = $this->mysql->prepare("
            SELECT noindex, tgl_byr, nm_perawatan, biaya, jumlah, totalbiaya, status
            FROM billing
            WHERE no_rawat = ?
              AND totalbiaya > 0
              AND status NOT IN ('-','Tagihan','TtlObat','TtlRanap Dokter','TtlRanap Paramedis','TtlRalan Dokter','TtlRalan Paramedis','TtlKamar','TtlTambahan','TtlRetur Obat','TtlResep Pulang','TtlPotongan','TtlLaborat','TtlOperasi','TtlRadiologi')
            ORDER BY noindex ASC
            LIMIT 40
        ");
        $stBill->execute([$noRawat]);
        $chargeRefs = [];
        $totalGross = 0.0;
        foreach ($stBill->fetchAll(\PDO::FETCH_ASSOC) as $idx => $b) {
            $tot = (float) ($b['totalbiaya'] ?? 0);
            $qty = max(1.0, (float) ($b['jumlah'] ?? 1));
            $unit = (float) ($b['biaya'] ?? ($tot / $qty));
            $totalGross += $tot;

            $ciKey = "{$noRawat}|charge|{$noSep}|{$idx}";
            $ciId = $this->stateStore->getModuleResourceId($this->moduleKey(), $ciKey);
            $occIso = PlaybookHelper::toUtcIso(($b['tgl_byr'] ?? '') . ' 12:00:00', $visit['tgl_registrasi'] ?? null);
            $charge = [
                'resourceType'     => 'ChargeItem',
                'status'           => 'billable',
                'code'             => ['text' => trim((string) ($b['nm_perawatan'] ?? $b['status'] ?? 'Tindakan/Obat'))],
                'subject'          => ['reference' => "Patient/{$idPasien}"],
                'context'          => ['reference' => $encRef],
                'occurrencePeriod' => ['start' => $occIso, 'end' => $occIso],
                'quantity'         => ['value' => $qty],
                'account'          => [['reference' => $accRef]],
                'extension'        => [
                    ['url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/unitPrice',  'valueMoney' => ['value' => $unit, 'currency' => 'IDR']],
                    ['url' => 'https://fhir.kemkes.go.id/r4/StructureDefinition/totalPrice', 'valueMoney' => ['value' => $tot,  'currency' => 'IDR']],
                ],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'ChargeItem', 'ChargeItem', $ciKey, $charge);
            $ciRef = $ciId ? "ChargeItem/{$ciId}" : "ChargeItem/ref:{$ciKey}";
            $chargeRefs[] = ['sequence' => $idx + 1, 'chargeItemReference' => ['reference' => $ciRef]];
        }

        if ($chargeRefs !== []) {
            $invKey = "{$noRawat}|invoice|{$noSep}";
            $invoice = [
                'resourceType'  => 'Invoice',
                'status'        => 'issued',
                'subject'       => ['reference' => "Patient/{$idPasien}"],
                'date'          => $endIso,
                'issuer'        => ['reference' => "Organization/{$this->config->orgId}"],
                'account'       => ['reference' => $accRef],
                'lineItem'      => $chargeRefs,
                'totalGross'    => ['value' => round($totalGross, 2), 'currency' => 'IDR'],
                'totalNet'      => ['value' => round($totalGross, 2), 'currency' => 'IDR'],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Invoice', 'Invoice', $invKey, $invoice);
        }
    }
}
