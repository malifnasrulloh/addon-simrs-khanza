<?php

declare(strict_types=1);

/**
 * ClinicalConsentModule — 51. TTE / General & Procedure Consent.
 *
 * Maps `siknu` tables:
 *  - surat_persetujuan_umum (22.6k+ rows 2025+) -> Consent (general-consent / patient-privacy)
 *  - persetujuan_penolakan_tindakan (8.8k+ rows 2025+) -> Consent (64293-4 / treatment, permit|deny)
 */
final class ClinicalConsentModule implements PlaybookModuleInterface
{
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
        return 'clinical_consent';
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

        $this->collectGeneralConsent($noRawat, $visit, $idPasien, $patientName, $encRef, $routeItem);
        $this->collectProcedureConsent($noRawat, $visit, $idPasien, $patientName, $encRef, $routeItem);
        $this->collectDelayConsent($noRawat, $visit, $idPasien, $patientName, $encRef, $routeItem);
    }

    private function collectGeneralConsent(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT no_surat, tanggal, pengobatan_kepada
            FROM surat_persetujuan_umum
            WHERE no_rawat = ?
            ORDER BY tanggal ASC LIMIT 3
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $docKey = PlaybookHelper::cleanText($row['no_surat'] ?? null) ?? (string) $idx;
            $payload = $this->buildConsentPayload(
                $idPasien,
                $patientName,
                $encRef,
                $iso,
                'patient-privacy',
                'Privacy Consent',
                'http://terminology.kemkes.go.id',
                'general-consent',
                'General Consent',
                'permit'
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Consent', 'Consent', "{$noRawat}|consent_umum|{$docKey}", $payload);
        }
    }

    private function collectProcedureConsent(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT no_pernyataan, tanggal, pernyataan
            FROM persetujuan_penolakan_tindakan
            WHERE no_rawat = ?
            ORDER BY tanggal ASC LIMIT 5
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $idx => $row) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $docKey = PlaybookHelper::cleanText($row['no_pernyataan'] ?? null) ?? (string) $idx;
            $stmtType = strtolower(trim((string) ($row['pernyataan'] ?? 'Persetujuan')));
            $provisionType = str_contains($stmtType, 'penolakan') || str_contains($stmtType, 'tolak') ? 'deny' : 'permit';

            $payload = $this->buildConsentPayload(
                $idPasien,
                $patientName,
                $encRef,
                $iso,
                'treatment',
                'Treatment',
                'http://loinc.org',
                '64293-4',
                'Procedure consent Document',
                $provisionType
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Consent', 'Consent', "{$noRawat}|consent_tindakan|{$docKey}", $payload);
        }
    }

    private function collectDelayConsent(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $encRef,
        callable $routeItem
    ): void {
        try {
            $st = $this->mysql->prepare("
                SELECT no_surat, tanggal, pelayanan_dilakukan, ditunda_karena, keterangan_ditunda, alternatif_diberikan
                FROM persetujuan_penundaan_pelayanan
                WHERE no_rawat = ?
                ORDER BY tanggal ASC
            ");
            $st->execute([$noRawat]);
            $rows = $st->fetchAll(\PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            return; // Keep backwards-compatible with minimal test schemas lacking this table
        }

        foreach ($rows as $idx => $row) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $docKey = PlaybookHelper::cleanText($row['no_surat'] ?? null) ?? (string) $idx;
            $payload = $this->buildConsentPayload(
                $idPasien,
                $patientName,
                $encRef,
                $iso,
                'treatment',
                'Treatment',
                'http://loinc.org',
                '57016-8',
                'Privacy policy acknowledgment Document',
                'permit'
            );
            $descParts = array_filter([
                PlaybookHelper::cleanText($row['pelayanan_dilakukan'] ?? null),
                ($rk = PlaybookHelper::cleanText($row['ditunda_karena'] ?? null)) !== null ? "Alasan: {$rk}" : null,
                ($ak = PlaybookHelper::cleanText($row['alternatif_diberikan'] ?? null)) !== null ? "Alternatif: {$ak}" : null,
            ]);
            if ($descParts !== []) {
                $payload['category'][0]['text'] = substr('Persetujuan Penundaan Pelayanan: ' . implode(' | ', $descParts), 0, 250);
            }
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Consent', 'Consent', "{$noRawat}|consent_penundaan|{$docKey}", $payload);
        }
    }

    private function buildConsentPayload(
        string $patientId,
        string $patientName,
        string $encRef,
        string $iso,
        string $scopeCode,
        string $scopeDisplay,
        string $catSystem,
        string $catCode,
        string $catDisplay,
        string $provisionType
    ): array {
        $endIso = gmdate('Y-m-d\TH:i:s\+00:00', (strtotime($iso) ?: time()) + 7 * 86400);

        return [
            'resourceType' => 'Consent',
            'status'       => 'active',
            'scope'        => [
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/consentscope',
                    'code'    => $scopeCode,
                    'display' => $scopeDisplay,
                ]],
            ],
            'category' => [[
                'coding' => [[
                    'system'  => $catSystem,
                    'code'    => $catCode,
                    'display' => $catDisplay,
                ]],
            ]],
            'patient'      => ['reference' => "Patient/{$patientId}"],
            'dateTime'     => $iso,
            'performer'    => [['reference' => "Patient/{$patientId}", 'display' => $patientName]],
            'organization' => [['reference' => "Organization/{$this->config->orgId}"]],
            'policy'       => [['uri' => 'http://satusehat.kemkes.go.id/fhir/consent-policy']],
            'verification' => [[
                'verified'         => true,
                'verifiedWith'     => ['reference' => "Patient/{$patientId}"],
                'verificationDate' => $iso,
            ]],
            'provision' => [
                'type'   => $provisionType,
                'period' => ['start' => $iso, 'end' => $endIso],
                'actor'  => [[
                    'role' => [
                        'coding' => [[
                            'system'  => 'http://terminology.hl7.org/CodeSystem/v3-ParticipationType',
                            'code'    => 'CST',
                            'display' => 'custodian',
                        ]],
                    ],
                    'reference' => ['reference' => "Organization/{$this->config->orgId}"],
                ]],
                'action' => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/consentaction',
                        'code'    => 'use',
                        'display' => 'Use',
                    ]],
                ]],
                'data' => [[
                    'meaning'   => 'dependents',
                    'reference' => ['reference' => $encRef],
                ]],
            ],
        ];
    }
}
