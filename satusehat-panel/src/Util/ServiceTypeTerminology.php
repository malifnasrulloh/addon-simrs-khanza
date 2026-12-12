<?php

/**
 * ServiceTypeTerminology - Encounter.serviceType resolution.
 *
 * Mirrors the original Java reference (SIMRS-Khanza
 * src/bridging/SatuSehatKirimEncounter.java, getClassCode): exactly THREE
 * conditions decide the encounter — Emergency (IGDK), Rawat Jalan (Ralan)
 * and Rawat Inap (Ranap). The serviceType codes come from the SATUSEHAT
 * terminology appendix (Lampiran Terminologi Encounter.serviceType,
 * RL 3.2/3.5/3.10 - Encounter.serviceType Code FHIR Terminology):
 *
 *   IGDK  -> http://terminology.hl7.org/CodeSystem/service-type  117  Emergency Medical
 *   Ralan -> http://terminology.hl7.org/CodeSystem/service-type  124  General Practice
 *   Ranap -> http://terminology.hl7.org/CodeSystem/service-type  557  Inpatients
 * Codes are the bare integers of the HL7 THO codesystem
 * (terminology.hl7.org/CodeSystem/service-type) — the ".0" shown in the
 * SATUSEHAT Excel appendix is only cell number formatting.
 *
 * @author malifnasrulloh
 */
declare(strict_types=1);

class ServiceTypeTerminology
{
    public const SYSTEM_HL7 = 'http://terminology.hl7.org/CodeSystem/service-type';
    public const SYSTEM_SNOMED = 'http://snomed.info/sct';
    public const SYSTEM_KEMKES = 'http://terminology.kemkes.go.id';

    /**
     * Resolve the Encounter.serviceType tuple from exactly three conditions.
     *
     * @param string $kdPoli      poliklinik.kd_poli ('IGDK' = emergency)
     * @param string $statusLanjut 'Ralan' | 'Ranap'
     * @param string $nmPoli      unused — kept for API compatibility
     * @return array{system: string, code: string, display: string}
     */
    public static function resolve(string $kdPoli, string $statusLanjut, string $nmPoli = ''): array
    {
        if (strtoupper(trim($kdPoli)) === 'IGDK') {
            return ['system' => self::SYSTEM_HL7, 'code' => '117', 'display' => 'Emergency Medical'];
        }

        return $statusLanjut === 'Ranap'
            ? ['system' => self::SYSTEM_HL7, 'code' => '557', 'display' => 'Inpatients']
            : ['system' => self::SYSTEM_HL7, 'code' => '124', 'display' => 'General Practice'];
    }

    /**
     * Full CodeableConcept for Encounter.serviceType (coding wrapper required
     * by the SATUSEHAT parser — the bare system/code object was rejected as
     * unparseable_resource).
     */
    public static function coding(string $kdPoli, string $statusLanjut, string $nmPoli = ''): array
    {
        $t = self::resolve($kdPoli, $statusLanjut, $nmPoli);
        return [
            'coding' => [
                [
                    'system'  => $t['system'],
                    'code'    => $t['code'],
                    'display' => $t['display'],
                ],
            ],
        ];
    }

    /**
     * Granular RL 3.2 / 3.5 / 3.10 + SIRS 2026 Encounter.serviceType resolution
     * per Lampiran Terminologi Encounter.serviceType Code FHIR Terminology.
     *
     * @return array{system: string, code: string, display: string}
     */
    public static function resolveDetailed(
        string $kdPoli,
        string $statusLanjut,
        string $nmPoli = '',
        string $kdBangsal = '',
        bool $isDoa = false,
        string $nmBangsal = ''
    ): array {
        if ($isDoa) {
            return ['system' => self::SYSTEM_HL7, 'code' => '85', 'display' => 'Death service information'];
        }

        $poliCode = strtoupper(trim($kdPoli));
        if ($poliCode === 'IGDK') {
            return ['system' => self::SYSTEM_HL7, 'code' => '117', 'display' => 'Emergency Medical'];
        }

        if ($statusLanjut === 'Ranap') {
            $roomHint = strtoupper(trim($kdBangsal . ' ' . $nmBangsal));
            if (str_contains($roomHint, 'NICU')) {
                return ['system' => self::SYSTEM_SNOMED, 'code' => '741073001', 'display' => 'Neonatal intensive care service'];
            }
            if (str_contains($roomHint, 'PICU')) {
                return ['system' => self::SYSTEM_SNOMED, 'code' => '310034009', 'display' => 'Pediatric intensive care service'];
            }
            if (str_contains($roomHint, 'ICU') || $poliCode === 'U0015') {
                return ['system' => self::SYSTEM_SNOMED, 'code' => '310032008', 'display' => 'Intensive care service'];
            }
            if (str_contains($roomHint, 'BBY') || str_contains($roomHint, 'BAYI')) {
                return ['system' => self::SYSTEM_SNOMED, 'code' => '840586005', 'display' => 'Neonatal service'];
            }
            if (str_starts_with($roomHint, 'ANK')) {
                return ['system' => self::SYSTEM_SNOMED, 'code' => '310066004', 'display' => 'Paediatric service'];
            }
        }

        // Direct siknu.poliklinik code & name matching against RL 3.2 / RL 3.5 / RL 3.10
        $byCode = [
            'U0003' => ['system' => self::SYSTEM_SNOMED, 'code' => '310066004', 'display' => 'Paediatric service'],
            'U0029' => ['system' => self::SYSTEM_SNOMED, 'code' => '310066004', 'display' => 'Paediatric service'],
            'U0004' => ['system' => self::SYSTEM_HL7,    'code' => '217',       'display' => 'Ophthalmology'],
            'U0005' => ['system' => self::SYSTEM_HL7,    'code' => '186',       'display' => 'Obstetrics & Gynaecology'],
            'U0024' => ['system' => self::SYSTEM_HL7,    'code' => '186',       'display' => 'Obstetrics & Gynaecology'],
            'U0013' => ['system' => self::SYSTEM_HL7,    'code' => '482',       'display' => 'Obstetrics'],
            'U0006' => ['system' => self::SYSTEM_HL7,    'code' => '221',       'display' => 'Surgery - General'],
            'U0014' => ['system' => self::SYSTEM_HL7,    'code' => '221',       'display' => 'Surgery - General'],
            'U0036' => ['system' => self::SYSTEM_HL7,    'code' => '221',       'display' => 'Surgery - General'],
            'U0007' => ['system' => self::SYSTEM_HL7,    'code' => '168',       'display' => 'Dermatology'],
            'U0008' => ['system' => self::SYSTEM_SNOMED, 'code' => '792848000', 'display' => 'Internal medicine service'],
            'U0009' => ['system' => self::SYSTEM_HL7,    'code' => '430',       'display' => 'Respiratory'],
            'U0027' => ['system' => self::SYSTEM_HL7,    'code' => '430',       'display' => 'Respiratory'],
            'U0030' => ['system' => self::SYSTEM_HL7,    'code' => '430',       'display' => 'Respiratory'],
            'U0010' => ['system' => self::SYSTEM_HL7,    'code' => '165',       'display' => 'Cardiology'],
            'U0011' => ['system' => self::SYSTEM_HL7,    'code' => '177',       'display' => 'Neurology'],
            'U0012' => ['system' => self::SYSTEM_HL7,    'code' => '218',       'display' => 'Orthopaedic Surgery'],
            'U0015' => ['system' => self::SYSTEM_SNOMED, 'code' => '310032008', 'display' => 'Intensive care service'],
            'U0017' => ['system' => self::SYSTEM_HL7,    'code' => '209',       'display' => 'Diag. Radiology /Xray /CT /Fluoroscopy'],
            'U0018' => ['system' => self::SYSTEM_HL7,    'code' => '88',        'display' => 'General Dental'],
            'U0020' => ['system' => self::SYSTEM_HL7,    'code' => '124',       'display' => 'General Practice'],
            'U0023' => ['system' => self::SYSTEM_KEMKES, 'code' => 'TK000322',  'display' => 'Medical Check Up Service'],
            'U0025' => ['system' => self::SYSTEM_HL7,    'code' => '222',       'display' => 'Urology'],
            'U0026' => ['system' => self::SYSTEM_SNOMED, 'code' => '310149003', 'display' => 'Ear, nose and throat service'],
            'U0028' => ['system' => self::SYSTEM_HL7,    'code' => '181',       'display' => 'Rehabilitation Medicine'],
            'U0034' => ['system' => self::SYSTEM_HL7,    'code' => '60',        'display' => 'Nutrition'],
            'U0035' => ['system' => self::SYSTEM_SNOMED, 'code' => '788122004', 'display' => 'Sexual health service'],
        ];
        if (isset($byCode[$poliCode]) && $statusLanjut !== 'Ranap') {
            return $byCode[$poliCode];
        }

        $nameUpper = strtoupper($nmPoli);
        if ($statusLanjut !== 'Ranap' && $nameUpper !== '') {
            $nameMap = [
                'ANAK'        => ['system' => self::SYSTEM_SNOMED, 'code' => '310066004', 'display' => 'Paediatric service'],
                'MATA'        => ['system' => self::SYSTEM_HL7,    'code' => '217',       'display' => 'Ophthalmology'],
                'OBGYN'       => ['system' => self::SYSTEM_HL7,    'code' => '186',       'display' => 'Obstetrics & Gynaecology'],
                'KANDUNGAN'   => ['system' => self::SYSTEM_HL7,    'code' => '186',       'display' => 'Obstetrics & Gynaecology'],
                'BEDAH SARAF' => ['system' => self::SYSTEM_HL7,    'code' => '216',       'display' => 'Neurosurgery'],
                'ORTHO'       => ['system' => self::SYSTEM_HL7,    'code' => '218',       'display' => 'Orthopaedic Surgery'],
                'BEDAH'       => ['system' => self::SYSTEM_HL7,    'code' => '221',       'display' => 'Surgery - General'],
                'DALAM'       => ['system' => self::SYSTEM_SNOMED, 'code' => '792848000', 'display' => 'Internal medicine service'],
                'JANTUNG'     => ['system' => self::SYSTEM_HL7,    'code' => '165',       'display' => 'Cardiology'],
                'PARU'        => ['system' => self::SYSTEM_HL7,    'code' => '430',       'display' => 'Respiratory'],
                'SARAF'       => ['system' => self::SYSTEM_HL7,    'code' => '177',       'display' => 'Neurology'],
                'SYARAF'      => ['system' => self::SYSTEM_HL7,    'code' => '177',       'display' => 'Neurology'],
                'UROLOGI'     => ['system' => self::SYSTEM_HL7,    'code' => '222',       'display' => 'Urology'],
                'NEFROLOGI'   => ['system' => self::SYSTEM_HL7,    'code' => '176',       'display' => 'Nephrology'],
                'THT'         => ['system' => self::SYSTEM_SNOMED, 'code' => '310149003', 'display' => 'Ear, nose and throat service'],
                'GIGI'        => ['system' => self::SYSTEM_HL7,    'code' => '88',        'display' => 'General Dental'],
                'KULIT'       => ['system' => self::SYSTEM_HL7,    'code' => '168',       'display' => 'Dermatology'],
                'GERIATRI'    => ['system' => self::SYSTEM_HL7,    'code' => '171',       'display' => 'Geriatric Medicine'],
                'REHAB'       => ['system' => self::SYSTEM_HL7,    'code' => '181',       'display' => 'Rehabilitation Medicine'],
                'JIWA'        => ['system' => self::SYSTEM_HL7,    'code' => '141',       'display' => 'Psychiatry (Requires Referral)'],
                'MCU'         => ['system' => self::SYSTEM_KEMKES, 'code' => 'TK000322',  'display' => 'Medical Check Up Service'],
            ];
            foreach ($nameMap as $kw => $tuple) {
                if (str_contains($nameUpper, $kw)) {
                    return $tuple;
                }
            }
        }

        return self::resolve($kdPoli, $statusLanjut, $nmPoli);
    }

    public static function codingDetailed(
        string $kdPoli,
        string $statusLanjut,
        string $nmPoli = '',
        string $kdBangsal = '',
        bool $isDoa = false,
        string $nmBangsal = ''
    ): array {
        $t = self::resolveDetailed($kdPoli, $statusLanjut, $nmPoli, $kdBangsal, $isDoa, $nmBangsal);
        return [
            'coding' => [
                [
                    'system'  => $t['system'],
                    'code'    => $t['code'],
                    'display' => $t['display'],
                ],
            ],
        ];
    }
}