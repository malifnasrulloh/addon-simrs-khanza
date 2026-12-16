#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Enrich `siknu.satu_sehat_ref_allergy` and rebuild `cache/alergisatusehat.iyem`
 * using 100% live SNOMED Browser FHIR R4 API (`snomedbrowser.org`).
 *
 * Usage:
 *   php php-service/scripts/enrich_allergy_dictionary.php [--apply-db]
 */

require_once __DIR__ . '/../lib/Logger.php';
require_once __DIR__ . '/../lib/satusehat/Config.php';
require_once __DIR__ . '/../lib/satusehat/AllergyDictionary.php';

$applyDb = in_array('--apply-db', $argv, true);
$baseDir = dirname(__DIR__);
$cacheFile = $baseDir . '/cache/alergisatusehat.iyem';

/**
 * Curated canonical substance lookup table derived from real `siknu` allergy entries
 * and their clinical Indonesian spellings/typos:
 *   [searchTermForSnomedApi, category, ecl, keywords...]
 */
$clinicalConcepts = [
    ['ceftriaxone', 'medication', '<<105590001', ['ceftriaxone', 'ceftriaxon', 'ceftri', 'ceftriaxone sodium']],
    ['amoxicillin', 'medication', '<<105590001', ['amoxicillin', 'amoxicilin', 'amoxilin', 'amoxcillin', 'amoxcilin', 'amoxillin', 'amoxicllin', 'amoxcicillin', 'amox', 'amoksisilin', 'amoksilin', 'amoxicil']],
    ['penicillin', 'medication', '<<105590001', ['penicillin', 'penicilin', 'penisilin', 'pinicilin', 'golongan penicillin']],
    ['ampicillin', 'medication', '<<105590001', ['ampicillin', 'ampicilin', 'ampisilin']],
    ['mefenamic acid', 'medication', '<<105590001', ['asam mefenamat', 'asmef', 'mefinal', 'ponstan', 'mefenamic acid']],
    ['metamizole', 'medication', '<<105590001', ['metamizol', 'metamizole', 'antalgin', 'metampiron', 'santagesik', 'antrain', 'novalgin', 'analsik']],
    ['paracetamol', 'medication', '<<105590001', ['paracetamol', 'parasetamol', 'acetaminophen', 'sanmol', 'pamol']],
    ['ibuprofen', 'medication', '<<105590001', ['ibuprofen', 'ibu profen', 'buprofen', 'proris']],
    ['levofloxacin', 'medication', '<<105590001', ['levofloxacin', 'levofloksasin']],
    ['ciprofloxacin', 'medication', '<<105590001', ['ciprofloxacin', 'ciprofloksasin', 'cipro']],
    ['cefadroxil', 'medication', '<<105590001', ['cefadroxil', 'cefadroksil', 'sefadroksil']],
    ['cefixime', 'medication', '<<105590001', ['cefixime', 'cefixim', 'sefiksim']],
    ['cefotaxime', 'medication', '<<105590001', ['cefotaxime', 'cefotaxim', 'sefotaksim']],
    ['ketorolac', 'medication', '<<105590001', ['ketorolac', 'ketorolak']],
    ['ranitidine', 'medication', '<<105590001', ['ranitidin', 'ranitidine']],
    ['diclofenac', 'medication', '<<105590001', ['natrium diclofenak', 'natrium diklofenak', 'kalium diklofenak', 'diklofenak', 'diclofenac', 'nadic', 'cataflam', 'voltaren']],
    ['clindamycin', 'medication', '<<105590001', ['clindamicin', 'clindamycin', 'klindamisin']],
    ['chloramphenicol', 'medication', '<<105590001', ['chloramphenicol', 'kloramfenikol']],
    ['erythromycin', 'medication', '<<105590001', ['eritromisin', 'erythromycin']],
    ['sulfonamide antibacterial', 'medication', '<<373873005', ['sulfa', 'sulfonamide']],
    ['trimethoprim and sulfamethoxazole', 'medication', '<<373873005', ['cotrimoxazole', 'kotrimoksazol', 'cotrim']],
    ['allopurinol', 'medication', '<<105590001', ['allopurinol', 'alopurinol']],
    ['dexamethasone', 'medication', '<<105590001', ['dexamethasone', 'deksametason', 'dexametason']],
    ['methylprednisolone', 'medication', '<<105590001', ['metylprednisolon', 'methylprednisolone', 'metilprednisolon']],
    ['chlorpheniramine', 'medication', '<<105590001', ['ctm', 'chlorphenamine', 'klorfeniramin']],
    ['amlodipine', 'medication', '<<105590001', ['amlodipin', 'amlodipine']],
    ['insulin', 'medication', '<<105590001', ['insulin']],
    ['aspirin', 'medication', '<<105590001', ['aspirin', 'asetosal', 'asam asetilsalisilat', 'aspilet']],
    ['piroxicam', 'medication', '<<105590001', ['piroxicam', 'piroksikam']],
    ['ketoprofen', 'medication', '<<105590001', ['ketoprofen', 'ketoproven']],
    ['metronidazole', 'medication', '<<105590001', ['metronidazole', 'metronidazol']],
    ['amikacin', 'medication', '<<105590001', ['amikasin', 'amikacin']],
    ['gentamicin', 'medication', '<<105590001', ['gentamicin', 'gentamisin']],
    ['azithromycin', 'medication', '<<105590001', ['azithromycin', 'azitromisin']],
    ['doxycycline', 'medication', '<<105590001', ['doxycycline', 'doksisiklin']],
    ['tetracycline', 'medication', '<<105590001', ['tetracycline', 'tetrasiklin', 'supertetra']],
    ['sucralfate', 'medication', '<<105590001', ['sucralfat', 'sucralfat syr', 'sukralfat']],
    ['attapulgite', 'medication', '<<105590001', ['attalpugit', 'attapulgite', 'new diatabs']],
    ['glibenclamide', 'medication', '<<105590001', ['gliben', 'glibenclamide', 'glibenklamid']],
    ['metformin', 'medication', '<<105590001', ['metformin']],
    ['omeprazole', 'medication', '<<105590001', ['omeprazole', 'omeprazol']],
    ['lansoprazole', 'medication', '<<105590001', ['lansoprazole', 'lansoprazol']],
    ['ondansetron', 'medication', '<<105590001', ['ondansetron']],
    ['domperidone', 'medication', '<<105590001', ['domperidone', 'domperidon']],
    ['tramadol', 'medication', '<<105590001', ['tramadol']],
    ['lidocaine', 'medication', '<<105590001', ['lidocaine', 'lidokain']],
    ['captopril', 'medication', '<<105590001', ['captopril', 'kaptopril']],
    ['simvastatin', 'medication', '<<105590001', ['simvastatin']],
    ['furosemide', 'medication', '<<105590001', ['furosemide', 'furosemid', 'lasix']],
    ['salbutamol', 'medication', '<<105590001', ['salbutamol']],
    ['ambroxol', 'medication', '<<105590001', ['ambroxol', 'ambroksol']],
    ['cetirizine', 'medication', '<<105590001', ['cetirizine', 'setirizin']],
    ['cholecalciferol', 'medication', '<<105590001', ['vitamin d', 'vit d']],
    ['vitamin b', 'medication', '<<105590001', ['vitamin b', 'vit b', 'neurobion']],
    ['antibacterial', 'medication', '<<105590001', ['antibiotik', 'antibiotika', 'antibiotik lupa nama obat', 'antibiotik (tidak ingat namanya)']],
    ['glucocorticoid', 'medication', '<<373873005', ['steroid', 'golongan steroid', 'kortikosteroid']],
    ['analgesic', 'medication', '<<373873005', ['obat antinyeri tidak tahu namanya', 'antinyeri', 'analgetik']],
    ['seafood', 'food', '<<105590001', ['seafood', 'seefood', 'makanan laut']],
    ['shrimp', 'food', '<<105590001', ['udang', 'udang segar', 'ebi', 'terasi']],
    ['crustacean', 'food', '<<105590001', ['kepiting', 'rajungan', 'lobster']],
    ['shellfish', 'food', '<<105590001', ['kerang']],
    ['squid', 'food', '<<105590001', ['cumi', 'cumi-cumi', 'sotong']],
    ['fish', 'food', '<<105590001', ['ikan', 'ikan laut', 'tongkol', 'tuna', 'lele', 'ikan asin']],
    ['egg protein', 'food', '<<105590001', ['telur', 'telor', 'telur ayam']],
    ['chicken', 'food', '<<226955001', ['ayam', 'ayam potong', 'ayam horen', 'daging ayam']],
    ['beef', 'food', '<<105590001', ['daging sapi', 'sapi']],
    ['milk protein', 'food', '<<105590001', ['susu', 'susu sapi']],
    ['peanut', 'food', '<<105590001', ['kacang', 'kacang tanah']],
    ['soybean', 'food', '<<105590001', ['kedelai', 'tahu', 'tempe']],
    ['chocolate', 'food', '<<105590001', ['coklat', 'cokelat']],
    ['house dust', 'environment', '<<105590001', ['debu', 'debu rumah']],
    ['tobacco smoke', 'environment', '<<105590001', ['debu rokok', 'asap rokok']],
    ['cold', 'environment', '<<105590001', ['dingin', 'cuaca dingin', 'udara dingin']],
    ['povidone iodine', 'medication', '<<105590001', ['betadine', 'povidone iodine']],
    ['latex', 'environment', '<<105590001', ['latex', 'karet', 'plester']],
];

function searchSnomedApi(string $term, ?string $ecl = null): ?array
{
    $vsUrl = 'http://snomed.info/sct?fhir_vs';
    if ($ecl !== null && $ecl !== '' && $ecl !== 'null') {
        $vsUrl .= '=ecl/' . urlencode($ecl);
    }
    $bases = [
        'https://tx.fhir.org/r4/ValueSet/$expand',
        'https://snomedbrowser.org/fhir/ValueSet/$expand',
    ];

    foreach ($bases as $base) {
        $url = $base
            . '?filter=' . urlencode($term)
            . '&count=25'
            . '&url=' . urlencode($vsUrl)
            . '&_format=json';

        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_TIMEOUT        => 15,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_USERAGENT      => 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36',
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'Cache-Control: no-cache'],
            ]);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($code === 200 && is_string($resp) && $resp !== '') {
                $data = json_decode($resp, true);
                $contains = $data['expansion']['contains'] ?? [];
                if (is_array($contains) && $contains !== []) {
                    $filtered = array_values(array_filter($contains, static function (array $item): bool {
                        $d = strtolower((string) ($item['display'] ?? ''));
                        foreach (['overdose', 'poisoning', 'igg', 'ige', 'immunoglobulin', 'immersion', 'eggplant', 'polistirex', 'allergy to', 'root canal', 'resistant', 'tested'] as $bad) {
                            if (str_contains($d, $bad)) {
                                return false;
                            }
                        }
                        return true;
                    }));
                    $pool = $filtered !== [] ? $filtered : $contains;
                    usort($pool, static function (array $a, array $b) use ($term): int {
                        $da = strtolower((string) ($a['display'] ?? ''));
                        $db = strtolower((string) ($b['display'] ?? ''));
                        $tl = strtolower($term);
                        $ea = ($da === $tl) ? 0 : (str_starts_with($da, $tl) ? 1 : 2);
                        $eb = ($db === $tl) ? 0 : (str_starts_with($db, $tl) ? 1 : 2);
                        if ($ea !== $eb) {
                            return $ea <=> $eb;
                        }
                        return strlen($da) <=> strlen($db);
                    });
                    return [
                        'code'    => (string) $pool[0]['code'],
                        'display' => (string) $pool[0]['display'],
                        'system'  => (string) ($pool[0]['system'] ?? 'http://snomed.info/sct'),
                    ];
                }
                if ($ecl !== null && $ecl !== 'null') {
                    return searchSnomedApi($term, null);
                }
            }
            if ($code === 429 || $code === 405 || $code === 0) {
                break; // switch to next server quickly instead of retrying same rate-limited host
            }
            usleep(250000 * $attempt);
        }
    }
    return null;
}

// 1. Load existing valid entries from cacheFile (preserving valid entries, stripping negations & unknowns)
$byKeyword = [];
if (file_exists($cacheFile)) {
    $raw = json_decode((string) file_get_contents($cacheFile), true);
    foreach ($raw['alergi'] ?? [] as $entry) {
        $kw = trim(preg_replace('/\s+/', ' ', strtolower((string) ($entry['keyword'] ?? ''))) ?? '');
        if ($kw === '' || SatuSehatAllergyDictionary::isNegativeText($kw)) {
            continue;
        }
        if (SatuSehatAllergyDictionary::isSendable($entry)) {
            $entry['keyword'] = $kw;
            $byKeyword[$kw] = $entry;
        }
    }
}

$snomedRefs = []; // code => ['code' => ..., 'system' => ..., 'display' => ...]
$resolved = 0;
$failed = [];

$onlyTerms = null;
foreach ($argv as $arg) {
    if (str_starts_with($arg, '--only=')) {
        $onlyTerms = array_flip(array_map('trim', explode(',', substr($arg, 7))));
    }
}

foreach ($clinicalConcepts as [$searchTerm, $category, $ecl, $keywords]) {
    if ($onlyTerms !== null && !isset($onlyTerms[$searchTerm])) {
        continue;
    }
    $hit = searchSnomedApi($searchTerm, $ecl);
    if ($hit === null) {
        $failed[] = $searchTerm;
        fwrite(STDERR, "[WARN] No SNOMED API hit for '{$searchTerm}'\n");
        continue;
    }
    $resolved++;
    $snomedRefs[$hit['code']] = $hit;
    foreach ($keywords as $kw) {
        $norm = trim(preg_replace('/\s+/', ' ', strtolower($kw)) ?? '');
        if ($norm === '' || SatuSehatAllergyDictionary::isNegativeText($norm)) {
            continue;
        }
        $byKeyword[$norm] = [
            'keyword'        => $norm,
            'category'       => $category,
            'coding_system'  => $hit['system'],
            'coding_code'    => $hit['code'],
            'coding_display' => $hit['display'],
            'text'           => 'Alergi ' . $norm,
        ];
    }
    fwrite(STDOUT, "[API] {$searchTerm} -> {$hit['code']} ({$hit['display']})\n");
    usleep(120000);
}

// 2. Also ensure common composite allergy entries found in siknu map cleanly to their primary allergen
$composites = [
    'ayam dan telur' => 'ayam',
    'telur dan ayam' => 'telur',
    'telur, ayam' => 'telur',
    'ayam , telur, seafood' => 'seafood',
    'telur, ayam, ikan' => 'telur',
    'ayam potong dan telur' => 'ayam',
    'ayam dan telor horn' => 'ayam',
    'ayam, seafood, telur' => 'seafood',
    'amoxicilin , ayam, telur' => 'amoxicilin',
    'ceftriaxone, santagesik' => 'ceftriaxone',
    'santagesik, metamizol' => 'santagesik',
    'metamizol ,ceftri' => 'ceftriaxone',
    'asam mefenamat, ketorolac, ibuprofen' => 'asam mefenamat',
    'golongan antalgin, penicillin dan amoxicillin' => 'amoxicillin',
    'antalgin/ metamizole/ metampiron' => 'antalgin',
    'cefadroxil , cefixime' => 'cefadroxil',
    'cefadroxil atau piroxicam' => 'cefadroxil',
    'cefixime, cefadroxil, eritromisin, amoxicilin' => 'amoxicilin',
    'santagesik,asam mefenamat,paracetamol,diklofenak' => 'santagesik',
    'metamizol, asam mefenamat, nadic, antalgin' => 'antalgin',
    'amoxicilin, allopurinol' => 'amoxicilin',
    'amoxicil, ampicilin, supertetra' => 'amoxicilin',
    'antalgin, ibuprofen' => 'antalgin',
    'ranitidin,amikasin' => 'ranitidin',
    'sistenol, amoxilin, contrexin' => 'amoxilin',
    'dexamethasone, metylprednisolon, ctm' => 'dexamethasone',
    'parasetamol, oat' => 'paracetamol',
    'buprofen, aspirin' => 'ibuprofen',
    'ibuprofen, vitamin b' => 'ibuprofen',
    'gliben, alopurinol, diklofenak' => 'allopurinol',
    'cotrim, asam asetilsalisilat sulfa, asa, omegesic' => 'cotrimoxazole',
    'amlodipin, ikan klotok, terasi' => 'amlodipin',
    'amoksisilin dan obat akhiran -lin' => 'amoxicillin',
    'obat abnntibiotik jenis cillin' => 'penicillin',
    'santagesik, ranit' => 'santagesik',
];
foreach ($composites as $compKw => $primaryKw) {
    if (isset($byKeyword[$primaryKw])) {
        $entry = $byKeyword[$primaryKw];
        $entry['keyword'] = $compKw;
        $entry['text'] = 'Alergi ' . $compKw;
        $byKeyword[$compKw] = $entry;
    }
}

ksort($byKeyword);
$outPayload = ['alergi' => array_values($byKeyword)];
file_put_contents($cacheFile, json_encode($outPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n");
echo sprintf("[IYEM] Wrote %d verified allergy entries to %s (concepts=%d, failed=%d)\n", count($byKeyword), $cacheFile, $resolved, count($failed));

if ($applyDb) {
    $cfg = new SatuSehatConfig($baseDir . '/.env');
    $pdo = new \PDO(
        "mysql:host={$cfg->dbHost};port={$cfg->dbPort};dbname={$cfg->dbName};charset=utf8mb4",
        $cfg->dbUser,
        $cfg->dbPass,
        [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
    );
    $pdo->beginTransaction();
    $st = $pdo->prepare("
        INSERT INTO satu_sehat_ref_allergy (kode, system, display)
        VALUES (?, ?, ?)
        ON DUPLICATE KEY UPDATE system = VALUES(system), display = VALUES(display)
    ");
    foreach ($snomedRefs as $ref) {
        $st->execute([$ref['code'], $ref['system'], substr($ref['display'], 0, 200)]);
    }
    // Also add 716186003 No known allergy reference
    $st->execute(['716186003', 'http://snomed.info/sct', 'No known allergy']);
    $pdo->commit();
    echo sprintf("[MYSQL] Upserted %d SNOMED-API concepts into satu_sehat_ref_allergy.\n", count($snomedRefs) + 1);
}
