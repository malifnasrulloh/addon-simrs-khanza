<?php

declare(strict_types=1);

/**
 * PlaybookHelper — Shared pure helpers for 2026/2027 SATUSEHAT playbook modules:
 *  - Noise/placeholder filtering (`-`, `=`, `0`, empty, `--`)
 *  - Indonesian decimal normalization (`36,7` -> `36.7`)
 *  - ISO-8601 UTC / +07:00 timestamp formatting
 *  - Standard SATUSEHAT FHIR Observation/Condition/Procedure/ServiceRequest/Composition factories
 */
final class PlaybookHelper
{
    /**
     * Return trimmed string if meaningful (not empty, `-`, `=`, `--`, `---`, `tidak ada`).
     */
    public static function cleanText(mixed $val): ?string
    {
        $s = trim((string) ($val ?? ''));
        if ($s === '') {
            return null;
        }
        $low = strtolower($s);
        if (in_array($low, ['-', '--', '---', '=', '==', 'null', 'n/a', 'na'], true)) {
            return null;
        }
        return $s;
    }

    /**
     * Return true only if value conveys an actual positive/present clinical finding
     * (filters out `-`, `=`, `tidak ada`, `disangkal`, `tidak pernah`, `0`).
     */
    public static function hasMeaningfulClinicalText(mixed $val): ?string
    {
        $s = self::cleanText($val);
        if ($s === null) {
            return null;
        }
        $low = strtolower(trim($s, " \t\n\r\0\x0B."));
        if (in_array($low, ['tidak ada', 'tidak', 'tdk ada', 'tdk', 'disangkal', 'nihil', 'kosong', 'normal', 'dbn', '0'], true)) {
            return null;
        }
        return $s;
    }

    /**
     * Parse numeric value from Khanza string (`36,7` -> 36.7, `120` -> 120.0).
     */
    public static function parseFloat(mixed $val): ?float
    {
        $s = self::cleanText($val);
        if ($s === null) {
            return null;
        }
        $s = str_replace(',', '.', $s);
        if (preg_match('/^-?\d+(?:\.\d+)?/', $s, $m)) {
            return (float) $m[0];
        }
        return null;
    }

    /**
     * Format MySQL date/datetime into ISO-8601 UTC (`Y-m-d\TH:i:s+00:00`) per SATUSEHAT R4 rules.
     * Guards against corrupt far-past/future years (e.g., `6201-12-16`) by falling back to $fallbackDate.
     */
    public static function toUtcIso(?string $dateTime, ?string $fallbackDate = null): string
    {
        $maxYear = (int) gmdate('Y') + 1;
        $isUsable = static function (string $val) use ($maxYear): bool {
            if ($val === '' || str_starts_with($val, '0000-00-00')) {
                return false;
            }
            if (preg_match('/^(\d{4})-\d{2}-\d{2}/', $val, $m)) {
                $y = (int) $m[1];
                return $y >= 2015 && $y <= $maxYear;
            }
            return true;
        };

        $raw = trim((string) ($dateTime ?? ''));
        if (!$isUsable($raw)) {
            $raw = trim((string) ($fallbackDate ?? ''));
        }
        if (!$isUsable($raw)) {
            return gmdate('Y-m-d\TH:i:s\+00:00');
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $raw .= ' 08:00:00';
        }
        try {
            $tzWib = new \DateTimeZone('Asia/Jakarta');
            $tzUtc = new \DateTimeZone('UTC');
            $dt = new \DateTimeImmutable($raw, $tzWib);
            return $dt->setTimezone($tzUtc)->format('Y-m-d\TH:i:s\+00:00');
        } catch (\Throwable $e) {
            return gmdate('Y-m-d\TH:i:s\+00:00');
        }
    }

    /**
     * Resolve Practitioner IHS ID for a pegawai NIK/NIP, falling back to the visit DPJP ID.
     */
    public static function resolvePractitionerId(\SatuSehatDatabase $db, ?string $nik, string $fallbackPractitionerId): string
    {
        $clean = trim((string) ($nik ?? ''));
        if ($clean !== '' && $clean !== '-') {
            $id = $db->getIhsPractitioner($clean);
            if ($id !== null && trim($id) !== '' && trim($id) !== '-') {
                return trim($id);
            }
        }
        return $fallbackPractitionerId;
    }

    /**
     * Build standard sqlite_module persist_keys payload so BundleTransactionExecutor
     * persists IDs into OrchestratorStateStore without requiring MySQL DDL changes.
     */
    public static function sqlitePersistKeys(string $moduleKey, string $localKey, string $fhirType, array $extraKeys = []): array
    {
        return [
            'sqlite_module' => $moduleKey,
            'sqlite_key'    => $localKey,
            'sqlite_type'   => $fhirType,
            'keys'          => $extraKeys !== [] ? $extraKeys : ['local_key' => $localKey],
        ];
    }

    public static function encounterRef(?string $existingEncId): string
    {
        $id = trim((string) ($existingEncId ?? ''));
        return ($id !== '' && $id !== '-') ? "Encounter/{$id}" : 'Encounter/';
    }

    /**
     * Route helper wrapper that checks OrchestratorStateStore for previously persisted ID
     * and computes canonical hash automatically for zero-HTTP delta updates / skips.
     */
    public static function emitModuleItem(
        \OrchestratorStateStore $stateStore,
        callable $routeItem,
        string $moduleKey,
        string $logicalType,
        string $fhirType,
        string $localKey,
        array $payload
    ): void {
        $existingId = $stateStore->getModuleResourceId($moduleKey, $localKey, $fhirType) ?? '';
        $persistKeys = self::sqlitePersistKeys($moduleKey, $localKey, $fhirType);

        if ($existingId !== '') {
            // Note: Many Playbook clinical resources (Observation/Composition/Procedure/ServiceRequest)
            // remain immutable once recorded; OrchestratorStateStore delta-hash skips unchanged PUTs.
            $payloadWithId = array_merge(['id' => $existingId], $payload);
            $routeItem($logicalType, $localKey, $existingId, $persistKeys, $payloadWithId, null);
        } else {
            // Inject deterministic non-pipe identifier ONLY on brand-new POSTs (zero hash churn on synced records).
            $payload = self::attachDeterministicIdentifier($fhirType, $localKey, $payload);
            $routeItem($logicalType, $localKey, '', $persistKeys, $payload, null);
        }
    }

    /**
     * Attach a pipe-free deterministic FHIR identifier on newly created Playbook resources
     * whose SATUSEHAT endpoints support `?identifier=` search (verified live).
     */
    public static function attachDeterministicIdentifier(string $fhirType, string $localKey, array $payload): array
    {
        if (!empty($payload['identifier'])) {
            return $payload;
        }
        $supported = [
            'Procedure'                => 'procedure',
            'ServiceRequest'           => 'servicerequest',
            'RiskAssessment'           => 'riskassessment',
            'Goal'                     => 'goal',
            'MedicationAdministration' => 'medicationadministration',
            'Observation'              => 'observation',
        ];
        if (!isset($supported[$fhirType]) || $localKey === '') {
            return $payload;
        }
        $orgId = '';
        if (!empty($payload['custodian']['reference']) && str_starts_with((string) $payload['custodian']['reference'], 'Organization/')) {
            $orgId = substr((string) $payload['custodian']['reference'], 13);
        } elseif (!empty($payload['managingOrganization']['reference']) && str_starts_with((string) $payload['managingOrganization']['reference'], 'Organization/')) {
            $orgId = substr((string) $payload['managingOrganization']['reference'], 13);
        } elseif (defined('SATUSEHAT_PLAYBOOK_ORG_ID') && (string) SATUSEHAT_PLAYBOOK_ORG_ID !== '') {
            $orgId = (string) SATUSEHAT_PLAYBOOK_ORG_ID;
        }
        if ($orgId === '') {
            return $payload;
        }
        $token = 'pb-' . substr(hash('sha256', "{$fhirType}|{$localKey}"), 0, 24);
        $payload['identifier'] = [[
            'system' => "http://sys-ids.kemkes.go.id/{$supported[$fhirType]}/{$orgId}",
            'value'  => $token,
        ]];
        return $payload;
    }

    /**
     * Build a canonical FHIR Observation for survey/exam/vital-signs.
     */
    public static function buildObservation(
        string $patientId,
        string $patientName,
        string $practitionerId,
        string $encounterRef,
        string $categoryCode,
        string $categoryDisplay,
        array $codeCodings,
        string $effectiveIso,
        array $valueFields,
        ?string $textValue = null,
        array $components = [],
        ?array $bodySiteCoding = null,
        ?array $basedOn = null,
        string $status = 'final'
    ): array {
        $obs = [
            'resourceType' => 'Observation',
            'status'       => $status,
            'category'     => [[
                'coding' => [[
                    'system'  => 'http://terminology.hl7.org/CodeSystem/observation-category',
                    'code'    => $categoryCode,
                    'display' => $categoryDisplay,
                ]],
            ]],
            'code' => [
                'coding' => $codeCodings,
            ],
            'subject' => [
                'reference' => "Patient/{$patientId}",
                'display'   => $patientName,
            ],
            'encounter' => [
                'reference' => $encounterRef,
            ],
            'effectiveDateTime' => $effectiveIso,
            'issued'            => $effectiveIso,
            'performer'         => [[
                'reference' => "Practitioner/{$practitionerId}",
            ]],
        ];

        foreach ($valueFields as $k => $v) {
            $obs[$k] = $v;
        }
        if ($textValue !== null && !isset($obs['valueString'])) {
            $obs['valueString'] = $textValue;
        }
        if ($components !== []) {
            $obs['component'] = $components;
        }
        if ($bodySiteCoding !== null) {
            $obs['bodySite'] = ['coding' => $bodySiteCoding];
        }
        if ($basedOn !== null && $basedOn !== []) {
            $obs['basedOn'] = $basedOn;
        }
        return $obs;
    }

    public static function xhtmlDiv(string $text): array
    {
        return [
            'status' => 'generated',
            'div'    => '<div xmlns="http://www.w3.org/1999/xhtml">'
                . htmlspecialchars($text, ENT_QUOTES | ENT_XML1, 'UTF-8')
                . '</div>',
        ];
    }

    /**
     * Parse positive bounded float (returns null if outside bounds or non-numeric).
     */
    public static function parsePositiveFloat(mixed $val, float $min = 0.0001, float $max = 1000000.0): ?float
    {
        $v = self::parseFloat($val);
        if ($v === null || $v < $min || $v > $max) {
            return null;
        }
        return $v;
    }

    /**
     * Build Postman-compliant FamilyMemberHistory (01/02/03/42) from RPK text.
     */
    public static function buildFamilyMemberHistory(string $patientId, string $patientName, string $iso, string $rpk): array
    {
        $lower = strtolower($rpk);
        $condCode = ['text' => $rpk];
        if (str_contains($lower, 'diabetes') || preg_match('/\bdm\b|kencing manis/i', $rpk)) {
            $condCode['coding'] = [[
                'system'  => 'http://snomed.info/sct',
                'code'    => '430679000',
                'display' => 'Family history of diabetes mellitus type 2',
            ]];
        } elseif (str_contains($lower, 'tremor')) {
            $condCode['coding'] = [[
                'system'  => 'http://snomed.info/sct',
                'code'    => '430726002',
                'display' => 'Family history of tremor',
            ]];
        }

        return [
            'resourceType'    => 'FamilyMemberHistory',
            'status'          => 'completed',
            'relationship'    => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/v3-RoleCode', 'code' => 'FAMMEMB', 'display' => 'family member']]],
            'deceasedBoolean' => false,
            'patient'         => ['reference' => "Patient/{$patientId}", 'display' => $patientName],
            'date'            => $iso,
            'condition'       => [[
                'code'               => $condCode,
                'contributedToDeath' => false,
                'onsetString'        => $rpk,
            ]],
        ];
    }

    /**
     * Build standard FHIR RiskAssessment (SNOMED 709510001 Assessment of risk for disease).
     */
    public static function buildRiskAssessment(
        string $patientId,
        string $patientName,
        string $practitionerId,
        string $encounterRef,
        string $iso,
        string $outcomeText,
        string $riskLevel = 'moderate',
        ?string $mitigation = null
    ): array {
        $disp = match ($riskLevel) {
            'high'     => 'High likelihood',
            'moderate' => 'Moderate likelihood',
            default    => 'Low likelihood',
        };
        $ra = [
            'resourceType'       => 'RiskAssessment',
            'status'             => 'final',
            'code'               => ['coding' => [['system' => 'http://snomed.info/sct', 'code' => '709510001', 'display' => 'Assessment of risk for disease']]],
            'subject'            => ['reference' => "Patient/{$patientId}", 'display' => $patientName],
            'encounter'          => ['reference' => $encounterRef],
            'occurrenceDateTime' => $iso,
            'performer'          => ['reference' => "Practitioner/{$practitionerId}"],
            'prediction'         => [[
                'outcome'         => ['text' => trim($outcomeText) !== '' ? trim($outcomeText) : 'Penilaian Risiko Klinis'],
                'qualitativeRisk' => ['coding' => [['system' => 'http://terminology.hl7.org/CodeSystem/risk-probability', 'code' => $riskLevel, 'display' => $disp]]],
            ]],
        ];
        if ($mitigation !== null && trim($mitigation) !== '') {
            $ra['mitigation'] = substr(trim($mitigation), 0, 500);
        }
        return $ra;
    }
}
