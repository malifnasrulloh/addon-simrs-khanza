<?php

namespace SatusehatPanel\Controller;

defined('PANEL_BASE') || exit('Direct script access denied.');

use SatusehatPanel\Core\Database;
use SatusehatPanel\Core\Config;
use SatusehatPanel\Util\RuleNumberResolver;

class AuditController
{
    /**
     * List audit log entries (most recent first) with server-side
     * pagination + filters and per-entry outcome summaries.
     */
    public static function list(): array
    {
        self::pruneOldAudits();
        $db = Database::getSqlite();

        $page = max((int) ($_GET['page'] ?? 1), 1);
        $perPage = min(max((int) ($_GET['per_page'] ?? 25), 1), 200);
        $patientFilter = $_GET['patient'] ?? '';
        $statusFilter  = $_GET['status'] ?? '';   // success | failed | partial
        $ruleFilter    = (int) ($_GET['rule_number'] ?? 0);
        $since = self::validDate($_GET['since'] ?? '');
        $until = self::validDate($_GET['until'] ?? '');

        $where = "WHERE 1=1";
        $params = [];
        if ($patientFilter !== '') {
            $where .= " AND a.patient_id = ?";
            $params[] = $patientFilter;
        }
        if ($statusFilter !== '') {
            $where .= " AND a.status = ?";
            $params[] = $statusFilter;
        }
        if ($ruleFilter > 0) {
            // Audits containing at least one entry failing with this rule.
            $where .= " AND EXISTS (SELECT 1 FROM send_entries se WHERE se.audit_id = a.id AND se.rule_number = ?)";
            $params[] = $ruleFilter;
        }
        if ($since !== '') {
            // Sargable form: datetime(?, '+1 day') is applied to the constant,
            // not the column, so idx_audit_created stays usable.
            $where .= " AND a.created_at >= ?";
            $params[] = $since . ' 00:00:00';
        }
        if ($until !== '') {
            $where .= " AND a.created_at < datetime(?, '+1 day')";
            $params[] = $until;
        }

        $countStmt = $db->prepare("SELECT COUNT(*) FROM audit_logs a {$where}");
        $countStmt->execute($params);
        $total = (int) $countStmt->fetchColumn();
        $pages = max((int) ceil($total / $perPage), 1);
        $page = min($page, $pages);
        $offset = ($page - 1) * $perPage;

        $stmt = $db->prepare("
            SELECT a.id, a.patient_id, a.resource_type, a.action, a.status,
                   a.error_message, a.user_identifier, a.created_at,
                   (SELECT COUNT(*) FROM send_entries se WHERE se.audit_id = a.id) AS entry_count,
                   (SELECT COUNT(*) FROM send_entries se WHERE se.audit_id = a.id AND se.status = 'sent') AS sent_count,
                   (SELECT COUNT(*) FROM send_entries se WHERE se.audit_id = a.id AND se.status != 'sent') AS failed_count
            FROM audit_logs a
            {$where}
            ORDER BY a.created_at DESC, a.id DESC
            LIMIT ? OFFSET ?
        ");
        $params[] = $perPage;
        $params[] = $offset;
        $stmt->execute($params);
        $logs = $stmt->fetchAll();

        return [
            'success' => true,
            'data' => $logs,
            'meta' => [
                'total' => $total,
                'page' => $page,
                'per_page' => $perPage,
                'pages' => $pages,
            ],
        ];
    }

    /**
     * Detail of an audit log: request/response payloads + per-entry outcomes
     * with resolved RuleNumber messages.
     */
    public static function detail(int $id): array
    {
        $db = Database::getSqlite();
        $stmt = $db->prepare("SELECT * FROM audit_logs WHERE id = ?");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            return ['success' => false, 'error' => 'Audit log not found'];
        }

        $entries = [];
        $stmt2 = $db->prepare("
            SELECT resource_type, status, rule_number, issue_text, satusehat_id, created_at
            FROM send_entries WHERE audit_id = ? ORDER BY id ASC
        ");
        $stmt2->execute([$id]);
        foreach ($stmt2->fetchAll() as $e) {
            $e['rule_message'] = $e['rule_number'] ? RuleNumberResolver::message((int) $e['rule_number']) : null;
            $entries[] = $e;
        }
        $row['entries'] = $entries;

        return ['success' => true, 'data' => $row];
    }

    /**
     * Aggregated stats for the ops view (T36): daily success rate and the
     * top failure rule numbers.
     */
    public static function stats(): array
    {
        $db = Database::getSqlite();

        $daily = $db->query("
            SELECT date(created_at) AS day,
                   COUNT(*) AS total,
                   SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) AS ok
            FROM audit_logs
            WHERE created_at >= datetime('now', '-30 days')
            GROUP BY date(created_at)
            ORDER BY day DESC
        ")->fetchAll();

        $ruleRows = $db->query("
            SELECT rule_number, COUNT(*) AS cnt
            FROM send_entries
            WHERE rule_number IS NOT NULL AND status != 'sent'
            GROUP BY rule_number
            ORDER BY cnt DESC
            LIMIT 20
        ")->fetchAll();

        $topRules = [];
        foreach ($ruleRows as $r) {
            $topRules[] = [
                'rule_number' => (int) $r['rule_number'],
                'count' => (int) $r['cnt'],
                'message' => RuleNumberResolver::message((int) $r['rule_number']),
            ];
        }

        $totals = $db->query("SELECT COUNT(*) AS total, SUM(CASE WHEN status='success' THEN 1 ELSE 0 END) AS ok FROM audit_logs")->fetch();

        return [
            'success' => true,
            'data' => [
                'daily' => $daily,
                'top_rules' => $topRules,
                'totals' => [
                    'audits' => (int) ($totals['total'] ?? 0),
                    'success' => (int) ($totals['ok'] ?? 0),
                    'success_rate' => ($totals['total'] ?? 0) > 0 ? round(((int) $totals['ok']) / (int) $totals['total'] * 100, 1) : null,
                ],
            ],
        ];
    }

    /**
     * Read-only mapping coverage audit across core SATUSEHAT master tables
     * and 90-day high-frequency unmapped items + non-ICD-10 SOAP visit gaps.
     */
    public static function mappingGaps(): array
    {
        $mysql = Database::getMysql();
        $cutoff90 = date('Y-m-d', strtotime('-90 days'));
        $cutoff2y = date('Y-m-d', strtotime('-2 years'));

        $coverageSpecs = [
            [
                'category' => 'obat',
                'label' => 'Obat (KFA)',
                'active_sql' => "SELECT COUNT(*) FROM databarang WHERE status = '1'",
                'mapped_sql' => "SELECT COUNT(DISTINCT db.kode_brng) FROM databarang db INNER JOIN satu_sehat_mapping_obat m ON m.kode_brng = db.kode_brng WHERE db.status = '1' AND m.obat_code IS NOT NULL AND TRIM(m.obat_code) NOT IN ('', '-')",
            ],
            [
                'category' => 'lab',
                'label' => 'Lab (LOINC)',
                'active_sql' => "SELECT COUNT(*) FROM template_laboratorium tl INNER JOIN jns_perawatan_lab jpl ON jpl.kd_jenis_prw = tl.kd_jenis_prw WHERE jpl.status = '1'",
                'mapped_sql' => "SELECT COUNT(DISTINCT tl.id_template) FROM template_laboratorium tl INNER JOIN jns_perawatan_lab jpl ON jpl.kd_jenis_prw = tl.kd_jenis_prw INNER JOIN satu_sehat_mapping_lab m ON m.id_template = tl.id_template WHERE jpl.status = '1' AND m.code IS NOT NULL AND TRIM(m.code) NOT IN ('', '-')",
            ],
            [
                'category' => 'radiologi',
                'label' => 'Radiologi (LOINC)',
                'active_sql' => "SELECT COUNT(*) FROM jns_perawatan_radiologi WHERE status = '1'",
                'mapped_sql' => "SELECT COUNT(DISTINCT r.kd_jenis_prw) FROM jns_perawatan_radiologi r INNER JOIN satu_sehat_mapping_radiologi m ON m.kd_jenis_prw = r.kd_jenis_prw WHERE r.status = '1' AND m.code IS NOT NULL AND TRIM(m.code) NOT IN ('', '-')",
            ],
            [
                'category' => 'poli_ralan',
                'label' => 'Poli Ralan (Location)',
                'active_sql' => "SELECT COUNT(*) FROM poliklinik WHERE status = '1'",
                'mapped_sql' => "SELECT COUNT(DISTINCT p.kd_poli) FROM poliklinik p INNER JOIN satu_sehat_mapping_lokasi_ralan m ON m.kd_poli = p.kd_poli WHERE p.status = '1' AND m.id_lokasi_satusehat IS NOT NULL AND TRIM(m.id_lokasi_satusehat) NOT IN ('', '-')",
            ],
            [
                'category' => 'kamar_ranap',
                'label' => 'Kamar Ranap (Location)',
                'active_sql' => "SELECT COUNT(*) FROM kamar WHERE statusdata = '1'",
                'mapped_sql' => "SELECT COUNT(DISTINCT k.kd_kamar) FROM kamar k INNER JOIN satu_sehat_mapping_lokasi_ranap m ON m.kd_kamar = k.kd_kamar WHERE k.statusdata = '1' AND m.id_lokasi_satusehat IS NOT NULL AND TRIM(m.id_lokasi_satusehat) NOT IN ('', '-')",
            ],
            [
                'category' => 'praktisi_nik',
                'label' => 'Praktisi NIK Valid (16 digit)',
                'active_sql' => "SELECT COUNT(*) FROM pegawai WHERE stts_aktif = 'AKTIF'",
                'mapped_sql' => "SELECT COUNT(*) FROM pegawai WHERE stts_aktif = 'AKTIF' AND no_ktp IS NOT NULL AND LENGTH(TRIM(no_ktp)) = 16",
            ],
        ];

        $summary = [];
        foreach ($coverageSpecs as $spec) {
            $active = self::safeScalar($mysql, $spec['active_sql']);
            $mapped = self::safeScalar($mysql, $spec['mapped_sql']);
            $summary[] = [
                'category' => $spec['category'],
                'label' => $spec['label'],
                'mapped' => $mapped,
                'active' => $active,
                'coverage_pct' => $active > 0 ? round(($mapped / $active) * 100, 1) : 100.0,
            ];
        }

        $unmappedQueries = [
            [
                'category' => 'obat',
                'sql' => "SELECT db.kode_brng AS code, db.nama_brng AS name, COUNT(*) AS usage_count
                    FROM detail_pemberian_obat dpo
                    INNER JOIN databarang db ON db.kode_brng = dpo.kode_brng
                    LEFT JOIN satu_sehat_mapping_obat m ON m.kode_brng = db.kode_brng AND m.obat_code IS NOT NULL AND TRIM(m.obat_code) NOT IN ('', '-')
                    WHERE dpo.tgl_perawatan >= ? AND db.status = '1' AND m.kode_brng IS NULL
                    GROUP BY db.kode_brng, db.nama_brng
                    ORDER BY usage_count DESC LIMIT 25",
                'params' => [$cutoff90],
            ],
            [
                'category' => 'lab',
                'sql' => "SELECT CAST(tl.id_template AS CHAR) AS code, tl.Pemeriksaan AS name, COUNT(*) AS usage_count
                    FROM detail_periksa_lab dpl
                    INNER JOIN template_laboratorium tl ON tl.id_template = dpl.id_template
                    INNER JOIN jns_perawatan_lab jpl ON jpl.kd_jenis_prw = tl.kd_jenis_prw
                    LEFT JOIN satu_sehat_mapping_lab m ON m.id_template = tl.id_template AND m.code IS NOT NULL AND TRIM(m.code) NOT IN ('', '-')
                    WHERE dpl.tgl_periksa >= ? AND jpl.status = '1' AND m.id_template IS NULL
                    GROUP BY tl.id_template, tl.Pemeriksaan
                    ORDER BY usage_count DESC LIMIT 25",
                'params' => [$cutoff90],
            ],
            [
                'category' => 'radiologi',
                'sql' => "SELECT jpr.kd_jenis_prw AS code, jpr.nm_perawatan AS name, COUNT(*) AS usage_count
                    FROM periksa_radiologi pr
                    INNER JOIN jns_perawatan_radiologi jpr ON jpr.kd_jenis_prw = pr.kd_jenis_prw
                    LEFT JOIN satu_sehat_mapping_radiologi m ON m.kd_jenis_prw = jpr.kd_jenis_prw AND m.code IS NOT NULL AND TRIM(m.code) NOT IN ('', '-')
                    WHERE pr.tgl_periksa >= ? AND jpr.status = '1' AND m.kd_jenis_prw IS NULL
                    GROUP BY jpr.kd_jenis_prw, jpr.nm_perawatan
                    ORDER BY usage_count DESC LIMIT 25",
                'params' => [$cutoff90],
            ],
            [
                'category' => 'poli_ralan',
                'sql' => "SELECT p.kd_poli AS code, p.nm_poli AS name, COUNT(*) AS usage_count
                    FROM reg_periksa rp
                    INNER JOIN poliklinik p ON p.kd_poli = rp.kd_poli
                    LEFT JOIN satu_sehat_mapping_lokasi_ralan m ON m.kd_poli = p.kd_poli AND m.id_lokasi_satusehat IS NOT NULL AND TRIM(m.id_lokasi_satusehat) NOT IN ('', '-')
                    WHERE rp.tgl_registrasi >= ? AND rp.status_lanjut = 'Ralan' AND p.status = '1' AND m.kd_poli IS NULL
                    GROUP BY p.kd_poli, p.nm_poli
                    ORDER BY usage_count DESC LIMIT 25",
                'params' => [$cutoff2y],
            ],
            [
                'category' => 'kamar_ranap',
                'sql' => "SELECT k.kd_kamar AS code, COALESCE(b.nm_bangsal, k.kd_kamar) AS name, COUNT(*) AS usage_count
                    FROM kamar_inap ki
                    INNER JOIN kamar k ON k.kd_kamar = ki.kd_kamar
                    LEFT JOIN bangsal b ON b.kd_bangsal = k.kd_bangsal
                    LEFT JOIN satu_sehat_mapping_lokasi_ranap m ON m.kd_kamar = k.kd_kamar AND m.id_lokasi_satusehat IS NOT NULL AND TRIM(m.id_lokasi_satusehat) NOT IN ('', '-')
                    WHERE ki.tgl_masuk >= ? AND k.statusdata = '1' AND m.kd_kamar IS NULL
                    GROUP BY k.kd_kamar, b.nm_bangsal
                    ORDER BY usage_count DESC LIMIT 25",
                'params' => [$cutoff2y],
            ],
        ];

        $unmappedTop = [];
        foreach ($unmappedQueries as $q) {
            foreach (self::safeRows($mysql, $q['sql'], $q['params']) as $row) {
                $unmappedTop[] = [
                    'category' => $q['category'],
                    'code' => (string) ($row['code'] ?? ''),
                    'name' => (string) ($row['name'] ?? ''),
                    'usage_count' => (int) ($row['usage_count'] ?? 0),
                ];
            }
        }
        usort($unmappedTop, static fn(array $a, array $b): int => $b['usage_count'] <=> $a['usage_count']);
        $unmappedTop = array_slice($unmappedTop, 0, 25);

        $soap90 = self::safeScalar(
            $mysql,
            "SELECT COUNT(*) FROM reg_periksa rp
             WHERE rp.tgl_registrasi >= ?
               AND (EXISTS (SELECT 1 FROM pemeriksaan_ralan pr WHERE pr.no_rawat = rp.no_rawat)
                    OR EXISTS (SELECT 1 FROM pemeriksaan_ranap pn WHERE pn.no_rawat = rp.no_rawat))",
            [$cutoff90]
        );
        $withoutIcd90 = self::safeScalar(
            $mysql,
            "SELECT COUNT(*) FROM reg_periksa rp
             WHERE rp.tgl_registrasi >= ?
               AND (EXISTS (SELECT 1 FROM pemeriksaan_ralan pr WHERE pr.no_rawat = rp.no_rawat)
                    OR EXISTS (SELECT 1 FROM pemeriksaan_ranap pn WHERE pn.no_rawat = rp.no_rawat))
               AND NOT EXISTS (SELECT 1 FROM diagnosa_pasien dp WHERE dp.no_rawat = rp.no_rawat)",
            [$cutoff90]
        );

        return [
            'success' => true,
            'data' => [
                'window_days' => 90,
                'summary' => $summary,
                'unmapped_top' => $unmappedTop,
                'non_icd_soap_90d' => [
                    'soap_visits_90d' => $soap90,
                    'without_icd_90d' => $withoutIcd90,
                    'pct_without_icd' => $soap90 > 0 ? round(($withoutIcd90 / $soap90) * 100, 1) : 0.0,
                ],
            ],
        ];
    }

    private static function safeScalar(\PDO $pdo, string $sql, array $params = []): int
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return (int) $stmt->fetchColumn();
        } catch (\Throwable $e) {
            return 0;
        }
    }

    private static function safeRows(\PDO $pdo, string $sql, array $params = []): array
    {
        try {
            $stmt = $pdo->prepare($sql);
            $stmt->execute($params);
            return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
        } catch (\Throwable $e) {
            return [];
        }
    }

    /**
     * CSV export of audit rows (matching the current filters).
     */
    public static function export(): void
    {
        $db = Database::getSqlite();

        $where = "WHERE 1=1";
        $params = [];
        foreach (['patient', 'status', 'since', 'until'] as $key) {
            if ($key === 'patient' && ($_GET['patient'] ?? '') !== '') {
                $where .= " AND patient_id = ?";
                $params[] = $_GET['patient'];
            }
            if ($key === 'status' && ($_GET['status'] ?? '') !== '') {
                $where .= " AND status = ?";
                $params[] = $_GET['status'];
            }
            if ($key === 'since' && self::validDate($_GET['since'] ?? '') !== '') {
                $where .= " AND created_at >= ?";
                $params[] = self::validDate($_GET['since']) . ' 00:00:00';
            }
            if ($key === 'until' && self::validDate($_GET['until'] ?? '') !== '') {
                $where .= " AND created_at < datetime(?, '+1 day')";
                $params[] = self::validDate($_GET['until']);
            }
        }

        $stmt = $db->prepare("
            SELECT id, patient_id, resource_type, status, error_message, user_identifier, created_at
            FROM audit_logs {$where} ORDER BY created_at DESC
        ");
        $stmt->execute($params);

        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="satusehat-audit-' . date('Ymd-His') . '.csv"');
        $out = fopen('php://output', 'w');
        fputcsv($out, ['ID', 'No. Rawat', 'Resource', 'Status', 'Error', 'User', 'Waktu']);
        while ($row = $stmt->fetch()) {
            fputcsv($out, [
                $row['id'],
                $row['patient_id'],
                $row['resource_type'],
                $row['status'],
                $row['error_message'],
                $row['user_identifier'],
                $row['created_at'],
            ]);
        }
        fclose($out);
        exit;
    }

    /**
     * Validate an optional Y-m-d query parameter.
     * Returns '' for empty/invalid input (caller treats as "no constraint").
     */
    private static function validDate(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }
        $d = \DateTime::createFromFormat('Y-m-d', $value);
        if ($d === false || $d->format('Y-m-d') !== $value) {
            return '';
        }
        return $value;
    }

    /**
     * Retention policy (T36): prune audit_logs + their send_entries older
     * than AUDIT_RETENTION_DAYS (default 90). Runs at most once per day —
     * the marker file avoids a sweep on every request.
     *
     * The marker is written only AFTER a successful prune so a failure is
     * retried on the next request, and the DELETE is chunked (SQLite caps
     * bound variables at 999) so large sweeps can't silently fail.
     */
    private static function pruneOldAudits(): void
    {
        $days = max(7, (int) Config::env('AUDIT_RETENTION_DAYS', '90'));
        $marker = __DIR__ . '/../../storage/.audit_prune_marker';
        if (is_file($marker) && (time() - (int) filemtime($marker)) < 86400) {
            return;
        }

        try {
            $db = Database::getSqlite();
            $cutoff = date('Y-m-d H:i:s', time() - $days * 86400);
            $stmt = $db->prepare("SELECT id FROM audit_logs WHERE created_at < ?");
            $stmt->execute([$cutoff]);
            $ids = array_column($stmt->fetchAll(), 'id');
            if (!empty($ids)) {
                foreach (array_chunk($ids, 400) as $chunk) {
                    $ph = implode(',', array_fill(0, count($chunk), '?'));
                    $db->prepare("DELETE FROM send_entries WHERE audit_id IN ({$ph})")->execute($chunk);
                    $db->prepare("DELETE FROM audit_logs WHERE id IN ({$ph})")->execute($chunk);
                }
            }
            @file_put_contents($marker, (string) time());
        } catch (\Throwable $e) {
            error_log('[PANEL] pruneOldAudits: ' . $e->getMessage());
        }
    }
}
