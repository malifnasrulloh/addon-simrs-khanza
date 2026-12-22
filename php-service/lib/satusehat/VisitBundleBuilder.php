<?php

declare(strict_types=1);

/**
 * VisitBundleBuilder — assembles a topologically sorted FHIR Transaction Bundle
 * for unsent resources of a single visit (`no_rawat`), wiring cross-resource
 * references via `urn:uuid:` and enforcing pre-flight prerequisite/placeholder gates.
 */
final class VisitBundleBuilder
{
    public const RESOURCE_DEPENDENCY_ORDER = [
        'RelatedPerson',
        'Coverage',
        'EpisodeOfCare',
        'Encounter',
        'Account',
        'Medication',
        'Device',
        'ServiceRequest',
        'Specimen',
        'Condition',
        'FamilyMemberHistory',
        'Observation',
        'ObservationTTV',
        'Procedure',
        'AllergyIntolerance',
        'MedicationRequest',
        'DeviceRequest',
        'Immunization',
        'MedicationDispense',
        'MedicationAdministration',
        'MedicationStatement',
        'DeviceDispense',
        'DeviceUseStatement',
        'NutritionOrder',
        'DiagnosticReport',
        'QuestionnaireResponse',
        'Goal',
        'CarePlan',
        'RiskAssessment',
        'ClinicalImpression',
        'ImagingStudy',
        'DocumentReference',
        'ChargeItem',
        'Invoice',
        'Claim',
        'Composition',
        'Consent',
        'Provenance',
        'Task',
    ];

    public const RESOURCE_PREREQUISITES = [
        'Condition'                => ['Encounter'],
        'FamilyMemberHistory'      => ['Encounter'],
        'Procedure'                => ['Encounter'],
        'AllergyIntolerance'       => ['Encounter'],
        'Observation'              => ['Encounter'],
        'ObservationTTV'           => ['Encounter'],
        'MedicationRequest'        => ['Encounter'],
        'MedicationDispense'       => ['Encounter', 'MedicationRequest'],
        'MedicationAdministration' => ['Encounter'],
        'MedicationStatement'      => ['Encounter'],
        'NutritionOrder'           => ['Encounter'],
        'ServiceRequest'           => ['Encounter'],
        'Specimen'                 => ['Encounter', 'ServiceRequest'],
        'DiagnosticReport'         => ['Encounter', 'ServiceRequest'],
        'Immunization'             => ['Encounter'],
        'Goal'                     => ['Encounter'],
        'CarePlan'                 => ['Encounter'],
        'RiskAssessment'           => ['Encounter'],
        'ClinicalImpression'       => ['Encounter'],
        'QuestionnaireResponse'    => ['Encounter'],
        'ImagingStudy'             => ['Encounter', 'ServiceRequest'],
        'DocumentReference'        => ['Encounter'],
        'DeviceRequest'            => ['Encounter'],
        'DeviceDispense'           => ['Encounter'],
        'DeviceUseStatement'       => ['Encounter'],
        'Account'                  => ['Coverage'],
        'ChargeItem'               => ['Encounter', 'Account'],
        'Invoice'                  => ['Account'],
        'Claim'                    => ['Encounter', 'Coverage'],
        'Composition'              => ['Encounter'],
        'Consent'                  => ['Encounter'],
        'EpisodeOfCare'            => ['Encounter'],
        'Task'                     => ['Encounter'],
    ];

    /**
     * Assemble a FHIR transaction Bundle from pre-built visit items.
     *
     * Each item shape:
     *   [
     *     'resource_type' => string,          // e.g. 'Condition' or 'ObservationTTV'
     *     'local_key'     => string,          // unique key in OrchestratorStateStore
     *     'persist_keys'  => ['table'=>..,'id_col'=>..,'keys'=>[...]],
     *     'payload'       => array,           // FHIR resource array
     *   ]
     *
     * @param array<string,string> $existingParentIds e.g. ['Encounter' => 'uuid', ...]
     * @return array{bundle:array, entry_metas:array, held:array, warnings:array}
     */
    public function buildFromItems(string $noRawat, array $items, array $existingParentIds = []): array
    {
        $held = [];
        $warnings = [];

        // 1. Placeholder pre-flight ban per item (never let placeholder leak to wire)
        $cleanItems = [];
        foreach ($items as $item) {
            $payload = $item['payload'] ?? null;
            if (!is_array($payload) || empty($payload['resourceType'])) {
                $held[] = ['item' => $item, 'reason' => 'invalid_payload'];
                continue;
            }
            $json = json_encode($payload);
            if ($json === false || str_contains($json, 'PLACEHOLDER')) {
                $held[] = ['item' => $item, 'reason' => 'placeholder_reference'];
                continue;
            }
            if (($payload['resourceType'] ?? '') === 'Encounter' && empty($payload['location'])) {
                $held[] = ['item' => $item, 'reason' => 'missing_location_rule_10120'];
                continue;
            }
            $cleanItems[] = $item;
        }

        // 2. Sort topologically into canonical FHIR dependency order
        usort($cleanItems, static function (array $a, array $b): int {
            $typeA = (string) ($a['resource_type'] ?? ($a['payload']['resourceType'] ?? ''));
            $typeB = (string) ($b['resource_type'] ?? ($b['payload']['resourceType'] ?? ''));
            $idxA = array_search($typeA, self::RESOURCE_DEPENDENCY_ORDER, true);
            $idxB = array_search($typeB, self::RESOURCE_DEPENDENCY_ORDER, true);
            return ($idxA !== false ? $idxA : 999) <=> ($idxB !== false ? $idxB : 999);
        });

        // 3. Iteratively filter out items whose prerequisite parents are neither
        //    in $existingParentIds nor present among the remaining items.
        $availableTypes = [];
        foreach ($existingParentIds as $pType => $pId) {
            if (is_string($pId) && trim($pId) !== '' && trim($pId) !== '-') {
                $availableTypes[$pType] = true;
            }
        }
        $accepted = [];
        foreach ($cleanItems as $item) {
            $logicalType = (string) ($item['resource_type'] ?? ($item['payload']['resourceType'] ?? ''));
            $fhirType = (string) $item['payload']['resourceType'];
            $reqs = self::RESOURCE_PREREQUISITES[$logicalType] ?? (self::RESOURCE_PREREQUISITES[$fhirType] ?? []);
            $missingReq = null;
            foreach ($reqs as $req) {
                if (empty($availableTypes[$req])) {
                    $missingReq = $req;
                    break;
                }
            }
            if ($missingReq !== null) {
                $held[] = ['item' => $item, 'reason' => "missing_prerequisite:{$missingReq}"];
                continue;
            }
            $accepted[] = $item;
            $availableTypes[$logicalType] = true;
            $availableTypes[$fhirType] = true;
        }

        // 4. Register entries and assign urn:uuid fullUrls
        $registry = new BundleReferenceRegistry();
        $entries = [];
        $entryMetas = [];

        foreach ($accepted as $item) {
            $payload = $item['payload'];
            $fhirType = (string) $payload['resourceType'];
            $uuid = self::genUuid();
            $persistKeys = $item['persist_keys'] ?? [];
            $keyMap = is_array($persistKeys['keys'] ?? null) ? $persistKeys['keys'] : [];
            $localKey = (string) ($item['local_key'] ?? $noRawat);

            $registry->register($fhirType, $uuid, $keyMap, $localKey);

            $entries[] = [
                'fullUrl'  => 'urn:uuid:' . $uuid,
                'resource' => $payload,
                'request'  => [
                    'method' => 'POST',
                    'url'    => $fhirType,
                ],
            ];
            $entryMetas[] = [
                'no_rawat'       => $noRawat,
                'resource_type'  => (string) ($item['resource_type'] ?? $fhirType),
                'fhir_type'      => $fhirType,
                'local_key'      => (string) ($item['local_key'] ?? $noRawat),
                'persist_keys'   => $persistKeys,
                'canonical_hash' => OrchestratorStateStore::canonicalHash($payload),
            ];
        }

        // 5. Rewrite internal cross-resource references (urn:uuid:... or existing single-parent IDs)
        foreach ($entries as $i => &$entry) {
            $ctxKeys = $entryMetas[$i]['persist_keys']['keys'] ?? [];
            if (!is_array($ctxKeys)) {
                $ctxKeys = [];
            }
            self::rewriteRefs($entry['resource'], $registry, $ctxKeys, $warnings, $existingParentIds);
        }
        unset($entry);

        // 6. Post-rewrite safety gate: hold entries still carrying trailing "/" or "/-"
        // references (e.g. Observation/, ImagingStudy/-, Specimen/) and cascade dependents
        $danglingUrls = [];
        $refItemByUrl = [];
        foreach ($entries as $i => $entry) {
            $url = (string) ($entry['fullUrl'] ?? '');
            $refItemByUrl[$url] = $i;
            if (($badRef = self::findDanglingReference($entry['resource'] ?? [])) !== null) {
                $danglingUrls[$url] = "dangling_or_dash_reference:{$badRef}";
            }
        }
        if ($danglingUrls !== []) {
            $changed = true;
            while ($changed) {
                $changed = false;
                foreach ($entries as $entry) {
                    $url = (string) ($entry['fullUrl'] ?? '');
                    if (isset($danglingUrls[$url])) {
                        continue;
                    }
                    if (self::referencesAnyUrl($entry['resource'] ?? [], $danglingUrls)) {
                        $danglingUrls[$url] = 'held:parent_dangling_reference';
                        $changed = true;
                    }
                }
            }
            $cleanEntries = [];
            $cleanMetas = [];
            foreach ($entries as $i => $entry) {
                $url = (string) ($entry['fullUrl'] ?? '');
                if (isset($danglingUrls[$url])) {
                    $m = $entryMetas[$i];
                    $held[] = [
                        'item'   => ['resource_type' => $m['resource_type'], 'local_key' => $m['local_key'], 'payload' => $entry['resource']],
                        'reason' => $danglingUrls[$url],
                    ];
                    $warnings[] = "{$m['resource_type']} ({$m['local_key']}): {$danglingUrls[$url]}";
                } else {
                    $cleanEntries[] = $entry;
                    $cleanMetas[] = $entryMetas[$i];
                }
            }
            $entries = $cleanEntries;
            $entryMetas = $cleanMetas;
        }

        return [
            'bundle' => [
                'resourceType' => 'Bundle',
                'type'         => 'transaction',
                'entry'        => array_values($entries),
            ],
            'entry_metas' => $entryMetas,
            'held'        => $held,
            'warnings'    => $warnings,
        ];
    }

    /**
     * Build a full visit package using VisitResourceAdapter (both Jalur A create
     * Bundle and Jalur B update candidates).
     */
    public function buildForVisit(array $visitRow, VisitResourceAdapter $adapter): array
    {
        $noRawat = (string) ($visitRow['no_rawat'] ?? '');
        $collected = $adapter->collectVisitItems($visitRow);

        $built = $this->buildFromItems(
            $noRawat,
            $collected['create_items'],
            $collected['existing_parent_ids']
        );

        $built['update_items'] = $collected['update_items'];
        $built['held'] = array_merge($collected['held'], $built['held']);
        $built['warnings'] = array_merge($collected['warnings'], $built['warnings']);
        return $built;
    }

    private static function rewriteRefs(
        array &$node,
        BundleReferenceRegistry $registry,
        array $contextKeys,
        array &$warnings,
        array $existingParentIds = []
    ): void {
        foreach ($node as $key => &$value) {
            if (is_array($value)) {
                self::rewriteRefs($value, $registry, $contextKeys, $warnings, $existingParentIds);
            } elseif (is_string($value) && $key === 'reference') {
                if (preg_match('#^([A-Za-z]+)/(.*)$#', $value, $m)) {
                    $type = $m[1];
                    $id = $m[2];
                    if ($registry->hasUuid($id)) {
                        $value = 'urn:uuid:' . $id;
                    } elseif (str_starts_with($id, 'ref:')) {
                        $targetLocalKey = substr($id, 4);
                        $uuid = $registry->resolveLocalKey($type, $targetLocalKey);
                        if ($uuid !== null) {
                            $value = 'urn:uuid:' . $uuid;
                        } else {
                            $warnings[] = "{$value} tidak ditemukan di entri bundle";
                        }
                    } elseif (($id === '' || $id === '-') && $registry->count($type) > 0) {
                        $uuid = $registry->resolve($type, $contextKeys);
                        if ($uuid !== null) {
                            $value = 'urn:uuid:' . $uuid;
                        } else {
                            $warnings[] = "{$type}/ tidak dapat dicocokkan ke entri bundle";
                        }
                    } elseif (
                        ($id === '' || $id === '-')
                        && in_array($type, ['Encounter', 'EpisodeOfCare'], true)
                        && !empty($existingParentIds[$type])
                        && trim((string) $existingParentIds[$type]) !== '-'
                    ) {
                        $value = "{$type}/" . trim((string) $existingParentIds[$type]);
                    }
                }
            }
        }
        unset($value);
    }

    private static function findDanglingReference(mixed $node): ?string
    {
        if (!is_array($node)) {
            return null;
        }
        foreach ($node as $k => $v) {
            if ($k === 'reference' && is_string($v) && preg_match('#^[A-Za-z]+/(?:[-\s]*$|ref:)#', trim($v)) === 1) {
                return trim($v);
            }
            if (is_array($v) && ($found = self::findDanglingReference($v)) !== null) {
                return $found;
            }
        }
        return null;
    }

    private static function referencesAnyUrl(mixed $node, array $urlMap): bool
    {
        if (!is_array($node)) {
            return false;
        }
        foreach ($node as $k => $v) {
            if ($k === 'reference' && is_string($v) && isset($urlMap[$v])) {
                return true;
            }
            if (is_array($v) && self::referencesAnyUrl($v, $urlMap)) {
                return true;
            }
        }
        return false;
    }

    private static function genUuid(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0f) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
