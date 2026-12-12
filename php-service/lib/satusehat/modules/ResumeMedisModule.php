<?php

declare(strict_types=1);

/**
 * ResumeMedisModule — 01. Rawat Jalan Sec 21 & 02. Rawat Inap Sec 22 Resume Medis.
 *
 * Reads `resume_pasien_ranap` (22.8k+ rows) and `resume_pasien` (2.1k+ rows) to enrich
 * the visit's `satu_sehat_composition` Composition payload with complete Kemkes/LOINC
 * structured sections (`TK000003` Anamnesis, `TK000007` Pemeriksaan Fisik,
 * `TK000009` Pemeriksaan Penunjang, `TK000004` Diagnosis, `TK000005` Tindakan/Prosedur,
 * `TK000013` Farmasi, `18776-5` Rencana Perawatan/RTL) instead of generating a duplicate Composition.
 */
final class ResumeMedisModule
{
    public static function enrichCompositionPayload(\PDO $mysql, string $noRawat, array $payload): array
    {
        $row = self::fetchResumeRow($mysql, $noRawat);
        if ($row === null) {
            return $payload;
        }

        $isRanap = $row['_source'] === 'resume_pasien_ranap';
        $existingType = (string) ($payload['type']['coding'][0]['code'] ?? '');
        if ($isRanap) {
            $payload['type'] = [
                'coding' => [[
                    'system'  => 'http://loinc.org',
                    'code'    => '34105-7',
                    'display' => 'Hospital Discharge summary',
                ]],
            ];
        } elseif ($existingType !== '97663-9') {
            $payload['type'] = [
                'coding' => [[
                    'system'  => 'http://loinc.org',
                    'code'    => '88645-7',
                    'display' => 'Outpatient hospital Discharge summary',
                ]],
            ];
        }

        $sections = [];
        if (($txt = PlaybookHelper::cleanText($row['keluhan_utama'] ?? null)) !== null) {
            $jalannya = PlaybookHelper::cleanText($row['jalannya_penyakit'] ?? null);
            $sections[] = self::sec('Anamnesis', 'http://terminology.kemkes.go.id', 'TK000003', 'Anamnesis',
                $txt . ($jalannya !== null ? " | Perjalanan penyakit: {$jalannya}" : ''));
        }
        if (($txt = PlaybookHelper::cleanText($row['pemeriksaan_fisik'] ?? null)) !== null) {
            $sections[] = self::sec('Pemeriksaan Fisik', 'http://terminology.kemkes.go.id', 'TK000007', 'Pemeriksaan Fisik', $txt);
        }
        $penunjang = trim((PlaybookHelper::cleanText($row['pemeriksaan_penunjang'] ?? null) ?? '') . ' ' . (PlaybookHelper::cleanText($row['hasil_laborat'] ?? null) ?? ''));
        if ($penunjang !== '') {
            $sections[] = self::sec('Pemeriksaan Penunjang', 'http://terminology.kemkes.go.id', 'TK000009', 'Pemeriksaan Penunjang', $penunjang);
        }
        $diagParts = array_filter([
            PlaybookHelper::cleanText($row['diagnosa_utama'] ?? null) ? (($row['kd_diagnosa_utama'] ?? '') . ' ' . $row['diagnosa_utama']) : null,
            PlaybookHelper::cleanText($row['diagnosa_sekunder'] ?? null) ? (($row['kd_diagnosa_sekunder'] ?? '') . ' ' . $row['diagnosa_sekunder']) : null,
            PlaybookHelper::cleanText($row['diagnosa_sekunder2'] ?? null) ? (($row['kd_diagnosa_sekunder2'] ?? '') . ' ' . $row['diagnosa_sekunder2']) : null,
        ]);
        if ($diagParts !== []) {
            $sections[] = self::sec('Diagnosis', 'http://terminology.kemkes.go.id', 'TK000004', 'Diagnosis', implode('; ', $diagParts));
        }
        $procText = PlaybookHelper::cleanText($row['tindakan_dan_operasi'] ?? null) ?? PlaybookHelper::cleanText($row['prosedur_utama'] ?? null);
        if ($procText !== null) {
            $sections[] = self::sec('Tindakan/Prosedur Medis', 'http://terminology.kemkes.go.id', 'TK000005', 'Tindakan/Prosedur Medis', $procText);
        }
        $farmasi = trim((PlaybookHelper::cleanText($row['obat_di_rs'] ?? null) ?? '') . ' ' . (PlaybookHelper::cleanText($row['obat_pulang'] ?? null) ?? ''));
        if ($farmasi !== '') {
            $sections[] = self::sec('Farmasi', 'http://terminology.kemkes.go.id', 'TK000013', 'Farmasi', $farmasi);
        }
        $rtlParts = array_filter([
            PlaybookHelper::cleanText($row['cara_keluar'] ?? null),
            PlaybookHelper::cleanText($row['keadaan'] ?? null),
            PlaybookHelper::cleanText($row['dilanjutkan'] ?? null),
            PlaybookHelper::cleanText($row['edukasi'] ?? null),
        ]);
        if ($rtlParts !== []) {
            $sections[] = self::sec('Perencanaan Perawatan', 'http://loinc.org', '18776-5', 'Plan of care note', implode(' | ', $rtlParts));
        }

        if ($sections !== []) {
            $existing = is_array($payload['section'] ?? null) ? $payload['section'] : [];
            // Merge without duplicate code entries
            $seen = [];
            foreach ($existing as $ex) {
                $c = $ex['code']['coding'][0]['code'] ?? '';
                if ($c !== '') {
                    $seen[$c] = true;
                }
            }
            foreach ($sections as $s) {
                $c = $s['code']['coding'][0]['code'] ?? '';
                if ($c !== '' && empty($seen[$c])) {
                    $existing[] = $s;
                    $seen[$c] = true;
                }
            }
            $payload['section'] = $existing;
        }

        return $payload;
    }

    private static function fetchResumeRow(\PDO $mysql, string $noRawat): ?array
    {
        try {
            $stRanap = $mysql->prepare("SELECT * FROM resume_pasien_ranap WHERE no_rawat = ? LIMIT 1");
            $stRanap->execute([$noRawat]);
            if ($r = $stRanap->fetch(\PDO::FETCH_ASSOC)) {
                $r['_source'] = 'resume_pasien_ranap';
                return $r;
            }
        } catch (\Throwable $e) {
            // Optional table
        }
        try {
            $stRalan = $mysql->prepare("SELECT * FROM resume_pasien WHERE no_rawat = ? LIMIT 1");
            $stRalan->execute([$noRawat]);
            if ($r = $stRalan->fetch(\PDO::FETCH_ASSOC)) {
                $r['_source'] = 'resume_pasien';
                return $r;
            }
        } catch (\Throwable $e) {
            // Optional table
        }
        return null;
    }

    private static function sec(string $title, string $system, string $code, string $display, string $text): array
    {
        return [
            'title' => $title,
            'code'  => ['coding' => [['system' => $system, 'code' => $code, 'display' => $display]]],
            'text'  => PlaybookHelper::xhtmlDiv($text),
        ];
    }
}
