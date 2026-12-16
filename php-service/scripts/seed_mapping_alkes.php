#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Seed `siknu.satu_sehat_mapping_alkes` from `docs/mapping-drafts/07_alkes_bmhp_kfa_ref.csv`
 * while excluding any item mapped in `satu_sehat_mapping_obat` and rejecting
 * clinically mismatched fuzzy candidates (e.g., Fluids, Gelang->Scissors/HPV,
 * Spalk->Sterilization, Foley->Coronary IVUS).
 *
 * Usage:
 *   php php-service/scripts/seed_mapping_alkes.php [--apply-db]
 */

require_once __DIR__ . '/../lib/satusehat/Config.php';

$applyDb = in_array('--apply-db', $argv, true);
$baseDir = dirname(__DIR__);
$csvFile = dirname($baseDir) . '/docs/mapping-drafts/07_alkes_bmhp_kfa_ref.csv';

if (!file_exists($csvFile)) {
    fwrite(STDERR, "CSV not found: {$csvFile}\n");
    exit(1);
}

$cfg = new SatuSehatConfig($baseDir . '/.env');
$pdo = new \PDO(
    "mysql:host={$cfg->dbHost};port={$cfg->dbPort};dbname={$cfg->dbName};charset=utf8mb4",
    $cfg->dbUser,
    $cfg->dbPass,
    [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]
);

$existingObat = [];
foreach ($pdo->query("SELECT kode_brng FROM satu_sehat_mapping_obat") as $r) {
    $existingObat[trim((string) $r['kode_brng'])] = true;
}

/**
 * Clinical semantic check: verify the KFA device display matches the RS item name.
 */
function isClinicallyCompatibleAlkes(string $namaBrng, string $kategori, string $kfaCode, string $kfaDisplay): array
{
    if ($kfaCode === '' || $kfaDisplay === '') {
        return [false, 'empty_kfa'];
    }
    if (in_array(strtolower(trim($kategori)), ['cairan', 'racikan', 'paten', 'obat'], true)) {
        return [false, 'non_alkes_category'];
    }
    $n = strtolower($namaBrng);
    $d = strtolower($kfaDisplay);

    // Explicitly block dangerous mismatches observed in CSV audit
    if ((str_contains($n, 'cateter') || str_contains($n, 'kateter')) && str_contains($d, 'coronary')) {
        return [false, 'foley_vs_coronary_mismatch'];
    }

    $rules = [
        '/(spuit|syringe)/i'                  => ['syringe'],
        '/(infuset|infus\s*set|sol\.?adm)/i'  => ['infusion', 'burette'],
        '/(venflon|iv\s*cath|abbocath|surflo)/i' => ['catheter', 'iv catheter'],
        '/(hansaplast|dermafix|plester|leukoplast|micropore|dressing|tegader|immofix)/i' => ['bandage', 'dressing', 'tape', 'plaster'],
        '/(canul|kanul|nasal)/i'              => ['cannula'],
        '/(kasa|gauze)/i'                     => ['gauze'],
        '/(underpad)/i'                       => ['underpad'],
        '/(handscoon|hanscoon|sarung tangan|glove)/i' => ['glove'],
        '/(needle|jarum|novofine|spinocan)/i' => ['needle'],
        '/(tranfusi|transfus)/i'              => ['transfusion'],
        '/(urobag|urine bag)/i'               => ['urine'],
        '/(masker)/i'                         => ['mask', 'masker'],
        '/(esu\b|couter)/i'                   => ['esu', 'electrosurgical'],
        '/(cateter|kateter|foley)/i'          => ['catheter', 'foley'],
        '/(bisturi|mess\b|scalpel)/i'         => ['scalpel', 'blade'],
        '/(spalk|splint)/i'                   => ['splint'],
        '/(gelang)/i'                         => ['bracelet', 'wristband', 'identification band'],
        '/(benang|silk|vicryl|chromic|catgut|nylon|prolene|suture)/i' => ['suture'],
        '/(suction)/i'                        => ['suction'],
        '/(ngt|feeding tube|stomach tube)/i'  => ['tube', 'feeding'],
        '/(ett|endotracheal)/i'               => ['endotracheal', 'tube'],
        '/(alkohol swab|alcohol swab)/i'      => ['swab'],
        '/(kapas|cotton)/i'                   => ['cotton'],
        '/(ekg|ecg|elektroda)/i'              => ['electrode'],
        '/(nebul)/i'                          => ['nebulizer'],
        '/(condom)/i'                         => ['condom'],
        '/(speculum|spekulum)/i'              => ['speculum'],
        '/(stetoskop|stethoscope)/i'          => ['stethoscope'],
    ];

    foreach ($rules as $pattern => $expectedWords) {
        if (preg_match($pattern, $n) === 1) {
            foreach ($expectedWords as $w) {
                if (str_contains($d, $w)) {
                    return [true, 'domain_rule_match'];
                }
            }
            return [false, 'domain_rule_mismatch'];
        }
    }

    // Fallback: >= 4-letter token overlap
    preg_match_all('/[a-z]{4,}/', $n, $mN);
    foreach ($mN[0] ?? [] as $tok) {
        if (in_array($tok, ['anak', 'dewasa', 'steril', 'non', 'with', 'plus', 'box'], true)) {
            continue;
        }
        if (str_contains($d, $tok)) {
            return [true, 'token_overlap'];
        }
    }

    return [false, 'unverified_match'];
}

$fh = fopen($csvFile, 'r');
$header = fgetcsv($fh, 0, ',', '"', '');
$idx = array_flip($header ?: []);

$accepted = [];
$skipped = [];

while (($row = fgetcsv($fh, 0, ',', '"', '')) !== false) {
    $kodeBrng = trim((string) ($row[$idx['kode_brng']] ?? ''));
    $namaBrng = trim((string) ($row[$idx['nama_brng']] ?? ''));
    $kategori = trim((string) ($row[$idx['kategori']] ?? ''));
    $kfaCode  = trim((string) ($row[$idx['best_kfa_alkes_code']] ?? ''));
    $kfaDisp  = trim((string) ($row[$idx['best_kfa_alkes_display']] ?? ''));

    if ($kodeBrng === '') {
        continue;
    }
    if (isset($existingObat[$kodeBrng])) {
        $skipped['overlap_obat'] = ($skipped['overlap_obat'] ?? 0) + 1;
        continue;
    }

    [$ok, $reason] = isClinicallyCompatibleAlkes($namaBrng, $kategori, $kfaCode, $kfaDisp);
    if (!$ok) {
        $skipped[$reason] = ($skipped[$reason] ?? 0) + 1;
        continue;
    }

    $accepted[] = [
        'kode_brng'     => $kodeBrng,
        'alkes_code'    => substr($kfaCode, 0, 20),
        'alkes_system'  => 'http://sys-ids.kemkes.go.id/kfa',
        'alkes_display' => substr($kfaDisp, 0, 150),
        'kfa_type'      => substr($kategori !== '' ? $kategori : 'Alkes', 0, 30),
    ];
}
fclose($fh);

echo sprintf("Accepted Alkes: %d | Skipped breakdown: %s\n", count($accepted), json_encode($skipped));
foreach (array_slice($accepted, 0, 10) as $sample) {
    echo "  KEEP: {$sample['kode_brng']} => {$sample['alkes_code']} ({$sample['alkes_display']})\n";
}

if ($applyDb && $accepted !== []) {
    $pdo->beginTransaction();
    $st = $pdo->prepare("
        INSERT INTO satu_sehat_mapping_alkes (kode_brng, alkes_code, alkes_system, alkes_display, kfa_type)
        VALUES (?, ?, ?, ?, ?)
        ON DUPLICATE KEY UPDATE
            alkes_code = VALUES(alkes_code),
            alkes_system = VALUES(alkes_system),
            alkes_display = VALUES(alkes_display),
            kfa_type = VALUES(kfa_type)
    ");
    foreach ($accepted as $item) {
        $st->execute([
            $item['kode_brng'],
            $item['alkes_code'],
            $item['alkes_system'],
            $item['alkes_display'],
            $item['kfa_type'],
        ]);
    }
    $pdo->commit();
    echo sprintf("[MYSQL] Seeded %d clean Alkes rows into satu_sehat_mapping_alkes.\n", count($accepted));
}
