<?php
/**
 * SIMRS Khanza - Mobile JKN & Antrean Online Read-Only Audit CLI
 *
 * Cross-matches SIMRS outpatient visits (Ralan, non-IGDK) against BPJS Antrean RS
 * across a date window (default: last 7 days including today) and categorizes all gaps.
 *
 * Usage:
 *   php8.4 audit_antrean.php                         # Last 7 days (default)
 *   php8.4 audit_antrean.php --days=7                # Last N days back from today
 *   php8.4 audit_antrean.php --from=2026-12-04 --to=2026-12-11
 *   php8.4 audit_antrean.php --tasks                 # Also inspect getListTask for anomalies/sample
 *   php8.4 audit_antrean.php --json                  # Output JSON summary + anomalies (no PII)
 */

declare(strict_types=1);

define('BASE_DIR', __DIR__);

require_once BASE_DIR . '/lib/Logger.php';
require_once BASE_DIR . '/lib/mobilejkn/Config.php';
require_once BASE_DIR . '/lib/mobilejkn/BpjsAntreanClient.php';
require_once BASE_DIR . '/lib/mobilejkn/Database.php';

$options = getopt('', ['help', 'days:', 'from:', 'to:', 'tasks', 'json']);

if (isset($options['help'])) {
    echo <<<HELP
SIMRS Khanza - Antrean Online Read-Only Audit CLI

Usage:
  php8.4 audit_antrean.php [options]

Options:
  --days=N         Number of lookback days from today (default: 7, i.e. 8 dates inclusive)
  --from=DATE      Start date (YYYY-MM-DD)
  --to=DATE        End date (YYYY-MM-DD)
  --tasks          Probe BPJS /antrean/getlisttask on incomplete/anomalous bookings
  --json           Print JSON output instead of human-readable tables
  --help           Show this help message

HELP;
    exit(0);
}

try {
    $config = new MobileJknConfig(BASE_DIR . '/.env');
} catch (\RuntimeException $e) {
    fwrite(STDERR, "[FATAL] Configuration error: {$e->getMessage()}\n");
    exit(1);
}

$days     = max(1, (int) ($options['days'] ?? 7));
$dateTo   = $options['to'] ?? date('Y-m-d');
$dateFrom = $options['from'] ?? date('Y-m-d', strtotime("{$dateTo} -{$days} days"));
$checkTasks = isset($options['tasks']);
$asJson     = isset($options['json']);

$log = new Logger($config->logDir, 'audit_antrean', 'ERROR', false, false);
$db  = new MobileJknDatabase($config, $log);
$pdo = $db->getPdo();
$api = new BpjsAntreanClient(
    $config->consId,
    $config->secretKey,
    $config->userKey,
    $config->baseUrl,
    $config->batchSize,
    $log,
    false
);

// Build list of dates inclusive
$dates = [];
$cur = strtotime($dateFrom);
$end = strtotime($dateTo);
while ($cur !== false && $end !== false && $cur <= $end) {
    $dates[] = date('Y-m-d', $cur);
    $cur = strtotime('+1 day', $cur);
}

$dailySummary = [];
$anomalies = [
    'missed_mapped_jkn_with_sep' => [],
    'missed_mapped_jkn_no_sep'   => [],
    'missed_mapped_non_jkn'      => [],
    'unmapped_skipped'           => [],
    'bpjs_not_in_simrs'          => [],
    'bpjs_incomplete'            => [],
    'simrs_batal_bpjs_active'    => [],
    'simrs_active_bpjs_batal'    => [],
    'premature_or_before_checkin'=> [],
    'stts_belum_no_evidence'     => [],
    'booking_status_gagal'       => [],
];

foreach ($dates as $tgl) {
    $stReg = $pdo->prepare("
        SELECT rp.no_rawat, rp.no_reg, rp.tgl_registrasi, rp.jam_reg, rp.no_rkm_medis,
               rp.kd_dokter, rp.kd_poli, rp.kd_pj, rp.stts,
               COALESCE(mp.kd_poli_bpjs, '') as kd_poli_bpjs,
               COALESCE(md.kd_dokter_bpjs, '') as kd_dokter_bpjs
        FROM reg_periksa rp
        LEFT JOIN maping_poli_bpjs mp ON mp.kd_poli_rs = rp.kd_poli
        LEFT JOIN maping_dokter_dpjpvclaim md ON md.kd_dokter = rp.kd_dokter
        WHERE rp.tgl_registrasi = ?
          AND rp.status_lanjut = 'Ralan'
          AND rp.kd_poli != 'IGDK'
    ");
    $stReg->execute([$tgl]);
    $regRows = $stReg->fetchAll();

    $stRef = $pdo->prepare("
        SELECT nobooking, no_rawat, norm, status, validasi, statuskirim, kodepoli, kodedokter, nomorreferensi
        FROM referensi_mobilejkn_bpjs
        WHERE tanggalperiksa = ?
    ");
    $stRef->execute([$tgl]);
    $refRows = $stRef->fetchAll();
    $refByNoRawat  = [];
    $refByNobooking = [];
    foreach ($refRows as $r) {
        if (!empty($r['no_rawat'])) {
            $refByNoRawat[$r['no_rawat']][] = $r;
        }
        $refByNobooking[$r['nobooking']] = $r;
        if (($r['status'] ?? '') === 'Gagal') {
            $anomalies['booking_status_gagal'][] = [
                'tgl' => $tgl, 'nobooking' => $r['nobooking'], 'no_rawat' => $r['no_rawat']
            ];
        }
    }

    $noRawats = array_column($regRows, 'no_rawat');
    $sepMap   = $db->fetchBatchSep($noRawats);
    $pemMap   = $db->fetchBatchPemeriksaanRalanRange($noRawats);
    $resepMap = $db->fetchBatchNoResep($noRawats);
    $taskMap  = $db->fetchBatchTaskStates($noRawats);

    $bpjsRes  = $api->getAntreanPendaftaranTanggal($tgl);
    $bpjsRows = ($bpjsRes['success'] && is_array($bpjsRes['data'])) ? $bpjsRes['data'] : [];

    $bpjsByKb = [];
    $bpjsByRm = [];
    $bpjsCounts = [
        'total' => count($bpjsRows),
        'selesai' => 0,
        'belum' => 0,
        'batal' => 0,
    ];
    foreach ($bpjsRows as $b) {
        $kb = (string) ($b['kodebooking'] ?? '');
        $bpjsByKb[$kb] = $b;
        $rm = (string) ($b['norekammedis'] ?? '');
        if ($rm !== '') {
            $bpjsByRm[$rm][] = $b;
        }
        $st = $b['status'] ?? '';
        if ($st === 'Selesai dilayani') $bpjsCounts['selesai']++;
        elseif ($st === 'Batal') $bpjsCounts['batal']++;
        else $bpjsCounts['belum']++;
    }

    $matchedBpjsKbs = [];
    $simrsCounts = [
        'total' => count($regRows),
        'mapped_active' => 0,
        'batal' => 0,
        'unmapped' => 0,
        'matched_bpjs' => 0,
    ];

    foreach ($regRows as $reg) {
        $nr     = $reg['no_rawat'];
        $isJkn  = ($reg['kd_pj'] === 'BPJ');
        $mapped = ($reg['kd_poli_bpjs'] !== '' && $reg['kd_dokter_bpjs'] !== '');

        if ($reg['stts'] === 'Batal') {
            $simrsCounts['batal']++;
        } elseif (!$mapped) {
            $simrsCounts['unmapped']++;
            $anomalies['unmapped_skipped'][] = [
                'tgl' => $tgl, 'no_rawat' => $nr, 'kd_pj' => $reg['kd_pj'],
                'kd_poli' => $reg['kd_poli'], 'kd_dokter' => $reg['kd_dokter']
            ];
        } else {
            $simrsCounts['mapped_active']++;
        }

        // Check early/pre-checkin Task 3 anomalies in local state
        $activeRef = null;
        foreach ($refByNoRawat[$nr] ?? [] as $candRef) {
            if (($candRef['status'] ?? '') !== 'Batal') {
                $activeRef = $candRef;
                break;
            }
        }
        $tState = $taskMap[$nr] ?? [];
        if (!empty($tState['3']) && $activeRef) {
            $w3  = $tState['waktu_3'] ?? '';
            $val = $activeRef['validasi'] ?? '';
            $regDt = trim(($reg['tgl_registrasi'] ?? '') . ' ' . ($reg['jam_reg'] ?? ''));
            $refAnchors = [];
            if ($val > '2000-01-01') {
                $tVal = strtotime($val);
                if ($tVal !== false) $refAnchors[] = $tVal;
            }
            if ($regDt !== '') {
                $tReg = strtotime($regDt);
                if ($tReg !== false) $refAnchors[] = $tReg;
            }
            $w3Ts = ($w3 !== '') ? strtotime($w3) : false;
            $minAnchorTs = !empty($refAnchors) ? min($refAnchors) : false;
            $isSignificantlyBefore = ($w3Ts !== false && $minAnchorTs !== false && ($minAnchorTs - $w3Ts) > 300);
            if (($activeRef['status'] ?? '') === 'Belum' || $isSignificantlyBefore) {
                $anomalies['premature_or_before_checkin'][] = [
                    'tgl' => $tgl, 'no_rawat' => $nr, 'nobooking' => $activeRef['nobooking'],
                    'ref_status' => $activeRef['status'], 'validasi' => $val, 'waktu_3' => $w3
                ];
            }
        }

        // Check post-grace stts=Belum without evidence ONLY if clinical/final tasks (4..7) were already sent
        $hasPostAdmisiTask = !empty($tState['4']) || !empty($tState['5']) || !empty($tState['6']) || !empty($tState['7']);
        if ($reg['stts'] === 'Belum' && $mapped && $tgl < date('Y-m-d') && $hasPostAdmisiTask) {
            $hasEv = isset($pemMap[$nr]) || isset($resepMap[$nr]);
            if (!$hasEv && (! $isJkn || !isset($sepMap[$nr]))) {
                $anomalies['stts_belum_no_evidence'][] = [
                    'tgl' => $tgl, 'no_rawat' => $nr, 'kd_pj' => $reg['kd_pj'],
                    'has_sep' => isset($sepMap[$nr])
                ];
            }
        }

        // Match to BPJS (prioritizing exact kodebooking, then non-Batal RM+poli match)
        $foundBpjs = null;
        if (isset($bpjsByKb[$nr])) {
            $foundBpjs = $bpjsByKb[$nr];
        } elseif (!empty($refByNoRawat[$nr])) {
            // Prefer non-Batal ref first
            foreach ($refByNoRawat[$nr] as $ref) {
                if (($ref['status'] ?? '') !== 'Batal' && isset($bpjsByKb[$ref['nobooking']])) {
                    $foundBpjs = $bpjsByKb[$ref['nobooking']];
                    break;
                }
            }
            if (!$foundBpjs) {
                foreach ($refByNoRawat[$nr] as $ref) {
                    if (isset($bpjsByKb[$ref['nobooking']])) {
                        $foundBpjs = $bpjsByKb[$ref['nobooking']];
                        break;
                    }
                }
            }
        }
        if (!$foundBpjs && !empty($bpjsByRm[$reg['no_rkm_medis']])) {
            // Prefer active (non-Batal) matching poli first
            foreach ($bpjsByRm[$reg['no_rkm_medis']] as $cand) {
                if (($cand['status'] ?? '') !== 'Batal' && ($cand['kodepoli'] ?? '') === $reg['kd_poli_bpjs']) {
                    $foundBpjs = $cand;
                    break;
                }
            }
            if (!$foundBpjs) {
                foreach ($bpjsByRm[$reg['no_rkm_medis']] as $cand) {
                    if (($cand['status'] ?? '') !== 'Batal') {
                        $foundBpjs = $cand;
                        break;
                    }
                }
            }
            if (!$foundBpjs) {
                $foundBpjs = $bpjsByRm[$reg['no_rkm_medis']][0];
            }
        }

        if ($foundBpjs) {
            $simrsCounts['matched_bpjs']++;
            $kb = (string) ($foundBpjs['kodebooking'] ?? '');
            $matchedBpjsKbs[$kb] = true;
            $bStatus = $foundBpjs['status'] ?? '';

            if ($reg['stts'] === 'Batal' && $bStatus !== 'Batal') {
                $anomalies['simrs_batal_bpjs_active'][] = [
                    'tgl' => $tgl, 'no_rawat' => $nr, 'kodebooking' => $kb,
                    'bpjs_status' => $bStatus, 'sumberdata' => $foundBpjs['sumberdata'] ?? ''
                ];
            } elseif ($reg['stts'] !== 'Batal' && $bStatus === 'Batal') {
                $anomalies['simrs_active_bpjs_batal'][] = [
                    'tgl' => $tgl, 'no_rawat' => $nr, 'kodebooking' => $kb,
                    'simrs_stts' => $reg['stts'], 'kd_pj' => $reg['kd_pj']
                ];
            }
        } elseif ($reg['stts'] !== 'Batal' && $mapped) {
            if ($isJkn) {
                if (isset($sepMap[$nr])) {
                    $anomalies['missed_mapped_jkn_with_sep'][] = [
                        'tgl' => $tgl, 'no_rawat' => $nr, 'kd_poli' => $reg['kd_poli'],
                        'no_sep' => $sepMap[$nr]['no_sep']
                    ];
                } else {
                    $anomalies['missed_mapped_jkn_no_sep'][] = [
                        'tgl' => $tgl, 'no_rawat' => $nr, 'kd_poli' => $reg['kd_poli'], 'stts' => $reg['stts']
                    ];
                }
            } else {
                $anomalies['missed_mapped_non_jkn'][] = [
                    'tgl' => $tgl, 'no_rawat' => $nr, 'kd_pj' => $reg['kd_pj'], 'kd_poli' => $reg['kd_poli']
                ];
            }
        }
    }

    // Collect candidate no_rawat for unmatched BPJS rows to detect Ralan->Ranap transfers
    $unmatchedRawats = [];
    foreach ($bpjsRows as $b) {
        $kb = (string) ($b['kodebooking'] ?? '');
        if (!isset($matchedBpjsKbs[$kb])) {
            $candNr = $refByNobooking[$kb]['no_rawat'] ?? $kb;
            if ($candNr !== '') {
                $unmatchedRawats[] = $candNr;
            }
        }
    }
    $ranapRawatSet = [];
    if (!empty($unmatchedRawats)) {
        $unmatchedRawats = array_values(array_unique($unmatchedRawats));
        $ph = implode(',', array_fill(0, count($unmatchedRawats), '?'));
        $stRanap = $pdo->prepare("SELECT no_rawat FROM reg_periksa WHERE no_rawat IN ($ph) AND status_lanjut = 'Ranap'");
        $stRanap->execute($unmatchedRawats);
        foreach ($stRanap->fetchAll() as $rr) {
            $ranapRawatSet[$rr['no_rawat']] = true;
        }
    }
    $simrsCounts['ranap_transfer'] = 0;

    foreach ($bpjsRows as $b) {
        $kb = (string) ($b['kodebooking'] ?? '');
        $st = $b['status'] ?? '';
        if (!isset($matchedBpjsKbs[$kb])) {
            $ref = $refByNobooking[$kb] ?? null;
            $candNr = $ref['no_rawat'] ?? $kb;
            if (isset($ranapRawatSet[$candNr])) {
                $simrsCounts['ranap_transfer']++;
            } else {
                $anomalies['bpjs_not_in_simrs'][] = [
                    'tgl' => $tgl, 'kodebooking' => $kb, 'bpjs_status' => $st,
                    'sumberdata' => $b['sumberdata'] ?? '', 'in_ref' => $ref !== null,
                    'ref_status' => $ref['status'] ?? null, 'ref_no_rawat' => $ref['no_rawat'] ?? null,
                ];
            }
        }
        if ($st !== 'Selesai dilayani' && $st !== 'Batal') {
            $entry = [
                'tgl' => $tgl, 'kodebooking' => $kb, 'bpjs_status' => $st,
                'kodepoli' => $b['kodepoli'] ?? '', 'sumberdata' => $b['sumberdata'] ?? '',
                'jampraktek' => $b['jampraktek'] ?? '',
                'ref_no_rawat' => $refByNobooking[$kb]['no_rawat'] ?? null,
                'ref_status' => $refByNobooking[$kb]['status'] ?? null,
            ];
            if ($checkTasks && $tgl < date('Y-m-d')) {
                $tRes = $api->getListTask($kb);
                $entry['bpjs_tasks'] = array_map(fn($x) => $x['taskid'] ?? '', $tRes['data'] ?? []);
            }
            $anomalies['bpjs_incomplete'][] = $entry;
        }
    }

    $dailySummary[$tgl] = ['simrs' => $simrsCounts, 'bpjs' => $bpjsCounts];
}

if ($asJson) {
    echo json_encode([
        'range'   => ['from' => $dateFrom, 'to' => $dateTo],
        'summary' => $dailySummary,
        'counts'  => array_map('count', $anomalies),
        'anomalies' => $anomalies,
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n";
    exit(0);
}

echo "═══════════════════════════════════════════════════════════════════════════\n";
echo "  ANTREAN ONLINE AUDIT ({$dateFrom} .. {$dateTo})\n";
echo "═══════════════════════════════════════════════════════════════════════════\n";
printf("%-12s | %6s %6s %5s %6s | %6s %7s %6s %5s\n",
    'Tanggal', 'SIMRS', 'Mapped', 'Batal', 'Match', 'BPJS', 'Selesai', 'Belum', 'Batal');
echo str_repeat('-', 75) . "\n";
foreach ($dailySummary as $tgl => $d) {
    $s = $d['simrs'];
    $b = $d['bpjs'];
    printf("%-12s | %6d %6d %5d %6d | %6d %7d %6d %5d\n",
        $tgl, $s['total'], $s['mapped_active'], $s['batal'], $s['matched_bpjs'],
        $b['total'], $b['selesai'], $b['belum'], $b['batal']);
}

echo "\n── Anomaly Breakdown ──────────────────────────────────────────────────────\n";
foreach ($anomalies as $k => $list) {
    printf("  %-32s : %d\n", $k, count($list));
}
if (!empty($anomalies['bpjs_incomplete'])) {
    $pastIncomplete = array_filter($anomalies['bpjs_incomplete'], fn($x) => $x['tgl'] < date('Y-m-d'));
    if (!empty($pastIncomplete)) {
        echo "\n── Past-Date Incomplete on BPJS ───────────────────────────────────────────\n";
        foreach ($pastIncomplete as $item) {
            echo "  [{$item['tgl']}] {$item['kodebooking']} ({$item['kodepoli']}, {$item['sumberdata']}, status={$item['bpjs_status']}, ref_nr={$item['ref_no_rawat']}, ref_st={$item['ref_status']})\n";
        }
    }
}
exit(0);
