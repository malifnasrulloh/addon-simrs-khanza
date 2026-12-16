<?php

/**
 * AllergyDictionary - Manager for the alergisatusehat.iyem dictionary.
 * Maps custom string inputs to SNOMED CT and FHIR Allergy categories.
 *
 * @author malifnasrulloh (converted from Java by Antigravity)
 */

declare(strict_types=1);

class SatuSehatAllergyDictionary
{
    private string $cacheFile;
    private array $dictionary = [];
    private Logger $log;

    public function __construct(string $cacheFile, Logger $log)
    {
        $this->cacheFile = $cacheFile;
        $this->log = $log;
        $this->load();
    }

    private function load(): void
    {
        if (!file_exists($this->cacheFile)) {
            $this->log->warning("[DICTIONARY] Cache file not found at {$this->cacheFile}. Will create new.");
            $this->dictionary = [];
            return;
        }

        $json = file_get_contents($this->cacheFile);
        $data = json_decode($json, true);

        if (json_last_error() === JSON_ERROR_NONE && isset($data['alergi']) && is_array($data['alergi'])) {
            $this->dictionary = $data['alergi'];
            $this->cleanInvalidEntries();
        } else {
            $this->log->warning("[DICTIONARY] Failed to parse cache file. Starting fresh.");
            $this->dictionary = [];
        }
    }

    private function cleanInvalidEntries(): void
    {
        $initialCount = count($this->dictionary);
        $cleanedDictionary = [];
        $hasChanges = false;

        foreach ($this->dictionary as $entry) {
            $kw = isset($entry['keyword']) ? trim(preg_replace('/\s+/', ' ', strtolower((string) $entry['keyword']))) : '';
            if (self::isNegativeText($kw)) {
                $hasChanges = true;
                continue;
            }
            $cleanedDictionary[] = $entry;
        }

        if ($hasChanges) {
            $this->dictionary = $cleanedDictionary;
            $this->log->info("[DICTIONARY] Cleaned up " . ($initialCount - count($this->dictionary)) . " invalid negative entries from cache.");
            $this->save();
        }
    }

    private function save(): void
    {
        $data = ['alergi' => $this->dictionary];
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (file_put_contents($this->cacheFile, $json) === false) {
            $this->log->error("[DICTIONARY] Failed to write cache to {$this->cacheFile}");
        }
    }

    public static function isNegativeText(string $keyword): bool
    {
        $normalized = trim(preg_replace('/\s+/', ' ', strtolower($keyword)) ?? '');
        $cleaned = trim(preg_replace('/[^a-z0-9]/', '', $normalized) ?? '');
        $negatives = [
            '', '-', '0', 'tidakada', 'tidakadaalergi', 'tdkada', 'tdkadaalergi',
            'tidakadariwayatalergi', 'tidkaada', 'tidaada', 'tdakada', 'tdiakada',
            'tidak', 'tdk', 'tak', 'nihil', 'disangkal', 'non', 'nonalergi',
            'negatif', 'negative', 'none', 'noallergy', 'noknownallergy', 'normal',
        ];
        if (
            $normalized === '' || $normalized === '-' || $normalized === '0'
            || in_array($cleaned, $negatives, true)
            || preg_match('/^(?:tidak|tidka|tida|tdak|tdiak|tdk|tak)(?:\s+(?:ada|punya|diketahui))?(?:\s+riwayat)?(?:\s+alergi.*)?$/i', $normalized) === 1
            || preg_match('/^(?:nihil|disangkal|negatif|non(?:\s+alergi)?)(?:\b.*)?$/i', $normalized) === 1
        ) {
            return true;
        }
        return false;
    }

    public static function isSendable(array $entry): bool
    {
        $code = trim((string) ($entry['coding_code'] ?? ''));
        $sys  = trim((string) ($entry['coding_system'] ?? ''));
        return $code !== ''
            && strtolower($code) !== 'unknown'
            && $code !== '-'
            && preg_match('/^\d{5,18}$/', $code) === 1
            && $sys !== '';
    }

    public function lookup(string $keyword): array
    {
        // Normalize keyword (remove newlines, tabs, and lowercase)
        $normalized = trim(preg_replace('/\s+/', ' ', strtolower($keyword)) ?? '');

        if (self::isNegativeText($normalized)) {
            return [
                'category'       => 'environment',
                'coding_system'  => 'http://snomed.info/sct',
                'coding_code'    => '716186003',
                'coding_display' => 'No known allergy',
                'text'           => 'No known allergy'
            ];
        }

        // Search the dictionary
        foreach ($this->dictionary as $entry) {
            if (isset($entry['keyword']) && strtolower($entry['keyword']) === $normalized) {
                return $entry;
            }
        }

        // If not found, add it to the dictionary and return fallback
        $this->log->info("[DICTIONARY] Keyword '{$normalized}' not found. Adding as unknown allergy mapping.");
        
        $newEntry = [
            'keyword'        => $normalized,
            'category'       => 'medication',
            'coding_system'  => 'http://snomed.info/sct',
            'coding_code'    => 'unknown', 
            'coding_display' => $normalized,
            'text'           => 'Alergi ' . $normalized
        ];

        $this->dictionary[] = $newEntry;
        $this->save();

        return $newEntry;
    }
}
