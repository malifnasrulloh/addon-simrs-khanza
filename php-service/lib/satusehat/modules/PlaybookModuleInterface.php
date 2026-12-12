<?php

declare(strict_types=1);

/**
 * PlaybookModuleInterface — Modular 2026/2027 SATUSEHAT playbook provider contract.
 *
 * Each module converts one cohesive clinical/administrative domain from `siknu`
 * into FHIR R4 resource payloads routed via BundleTransactionExecutor and persisted
 * either in MySQL `satu_sehat_*` tables or SQLite `playbook_resource_ids`.
 */
interface PlaybookModuleInterface
{
    public function moduleKey(): string;

    /**
     * Collect FHIR resources for a single visit (`no_rawat`).
     *
     * @param array    $visit             Enriched visit context (reg_periksa + discharge + death + room metadata)
     * @param string   $idPasien          SATUSEHAT Patient ID
     * @param string   $idDokter          SATUSEHAT Practitioner ID (visit DPJP)
     * @param array    $existingParentIds Known parent SATUSEHAT IDs (e.g., ['Encounter' => '...'])
     * @param callable $routeItem         fn(string $logicalType, string $localKey, string $existingId, array $persistKeys, array $payload, ?array $patchOps = null): void
     */
    public function collect(
        array $visit,
        string $idPasien,
        string $idDokter,
        array $existingParentIds,
        callable $routeItem
    ): void;
}
