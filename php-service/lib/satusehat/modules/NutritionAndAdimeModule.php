<?php

declare(strict_types=1);

/**
 * NutritionAndAdimeModule — 14. Use Case Gizi Playbook Module.
 *
 * Maps `siknu` tables:
 *  - skrining_gizi, skrining_nutrisi_anak (OC000184 + QuestionnaireResponse)
 *  - catatan_adime_gizi (Goal + CarePlan nutrition care plan)
 *  - detail_beri_diet + diet (fallback NutritionOrder when no ADIME row exists)
 */
final class NutritionAndAdimeModule implements PlaybookModuleInterface
{
    private \PDO $mysql;
    private \SatuSehatDatabase $db;
    private \OrchestratorStateStore $stateStore;

    public function __construct(
        \PDO $mysql,
        \SatuSehatDatabase $db,
        \OrchestratorStateStore $stateStore
    ) {
        $this->mysql = $mysql;
        $this->db = $db;
        $this->stateStore = $stateStore;
    }

    public function moduleKey(): string
    {
        return 'nutrition_adime';
    }

    public function collect(
        array $visit,
        string $idPasien,
        string $idDokter,
        array $existingParentIds,
        callable $routeItem
    ): void {
        $noRawat = (string) ($visit['no_rawat'] ?? '');
        if ($noRawat === '') {
            return;
        }
        $encRef = PlaybookHelper::encounterRef($existingParentIds['Encounter'] ?? null);
        $patientName = (string) ($visit['nm_pasien'] ?? '');

        $this->collectSkriningGizi($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectAdimeGoalAndCarePlan($noRawat, $visit, $idPasien, $patientName, $idDokter, $encRef, $routeItem);
        $this->collectFallbackDietOrders($noRawat, $visit, $idPasien, $idDokter, $encRef, $routeItem);
    }

    private function collectSkriningGizi(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        // Adult malnutrition screening
        $st = $this->mysql->prepare("
            SELECT s.*, pg.no_ktp AS petugas_ktp
            FROM skrining_gizi s
            LEFT JOIN pegawai pg ON pg.nik = s.nip
            WHERE s.no_rawat = ?
            ORDER BY s.tanggal DESC LIMIT 1
        ");
        $st->execute([$noRawat]);
        if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $score = (int) ($row['skor_total'] ?? 0);

            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000184', 'display' => 'Hasil skrining risiko malnutrisi']],
                $iso,
                ['valueQuantity' => ['value' => $score, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|gizi_skor|adult", $obs);
        }

        // Pediatric malnutrition screening
        $stAnak = $this->mysql->prepare("
            SELECT s.*, pg.no_ktp AS petugas_ktp
            FROM skrining_nutrisi_anak s
            LEFT JOIN pegawai pg ON pg.nik = s.nip
            WHERE s.no_rawat = ?
            ORDER BY s.tanggal DESC LIMIT 1
        ");
        $stAnak->execute([$noRawat]);
        if ($row = $stAnak->fetch(\PDO::FETCH_ASSOC)) {
            $iso = PlaybookHelper::toUtcIso($row['tanggal'] ?? null, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);
            $score = (int) ($row['total_hasil'] ?? 0);

            $obs = PlaybookHelper::buildObservation(
                $idPasien,
                $patientName,
                $perfId,
                $encRef,
                'exam',
                'Exam',
                [['system' => 'http://terminology.kemkes.go.id/CodeSystem/clinical-term', 'code' => 'OC000184', 'display' => 'Hasil skrining risiko malnutrisi']],
                $iso,
                ['valueQuantity' => ['value' => $score, 'unit' => '{score}', 'system' => 'http://unitsofmeasure.org', 'code' => '{score}']]
            );
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Observation', 'Observation', "{$noRawat}|gizi_skor|anak", $obs);
        }
    }

    private function collectAdimeGoalAndCarePlan(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $patientName,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $st = $this->mysql->prepare("
            SELECT ca.*, pg.no_ktp AS petugas_ktp
            FROM catatan_adime_gizi ca
            LEFT JOIN pegawai pg ON pg.nik = ca.nip
            WHERE ca.no_rawat = ?
            ORDER BY ca.tanggal ASC
            LIMIT 5
        ");
        $st->execute([$noRawat]);
        foreach ($st->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $tgl = (string) ($row['tanggal'] ?? '');
            $iso = PlaybookHelper::toUtcIso($tgl, $visit['tgl_registrasi'] ?? null);
            $perfId = PlaybookHelper::resolvePractitionerId($this->db, $row['petugas_ktp'] ?? '', $idDokter);

            $goalText = PlaybookHelper::cleanText($row['monitoring'] ?? '')
                ?? PlaybookHelper::cleanText($row['evaluasi'] ?? '')
                ?? PlaybookHelper::cleanText($row['intervensi'] ?? '');
            if ($goalText === null) {
                continue;
            }

            $goal = [
                'resourceType'    => 'Goal',
                'lifecycleStatus' => 'active',
                'category'        => [[
                    'coding' => [[
                        'system'  => 'http://terminology.hl7.org/CodeSystem/goal-category',
                        'code'    => 'dietary',
                        'display' => 'Dietary',
                    ]],
                ]],
                'description' => ['text' => substr($goalText, 0, 500)],
                'subject'     => ['reference' => "Patient/{$idPasien}", 'display' => $patientName],
                'startDate'   => substr($iso, 0, 10),
                'expressedBy' => ['reference' => "Practitioner/{$perfId}"],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'Goal', 'Goal', "{$noRawat}|adime_goal|{$tgl}", $goal);
        }
    }

    private function collectFallbackDietOrders(
        string $noRawat,
        array $visit,
        string $idPasien,
        string $idDokter,
        string $encRef,
        callable $routeItem
    ): void {
        $stCheck = $this->mysql->prepare("SELECT COUNT(*) FROM catatan_adime_gizi WHERE no_rawat = ?");
        $stCheck->execute([$noRawat]);
        if ((int) $stCheck->fetchColumn() > 0) {
            return; // ADIME-linked NutritionOrder already emitted by VisitResourceAdapter::collectNutritionOrders()
        }

        $stDiet = $this->mysql->prepare("
            SELECT dbd.tanggal, d.nama_diet
            FROM detail_beri_diet dbd
            INNER JOIN diet d ON d.kd_diet = dbd.kd_diet
            WHERE dbd.no_rawat = ?
            ORDER BY dbd.tanggal ASC, d.kd_diet ASC
        ");
        $stDiet->execute([$noRawat]);
        $grouped = [];
        foreach ($stDiet->fetchAll(\PDO::FETCH_ASSOC) as $r) {
            $tgl = (string) ($r['tanggal'] ?? '');
            $nm = trim((string) ($r['nama_diet'] ?? ''));
            if ($tgl !== '' && $nm !== '') {
                $grouped[$tgl][$nm] = true;
            }
        }
        $count = 0;
        foreach ($grouped as $tgl => $dietSet) {
            if (++$count > 5) {
                break;
            }
            $dietNames = implode('; ', array_keys($dietSet));
            if ($dietNames === '') {
                continue;
            }
            $iso = PlaybookHelper::toUtcIso($tgl . ' 08:00:00', $visit['tgl_registrasi'] ?? null);
            $payload = [
                'resourceType' => 'NutritionOrder',
                'status'       => 'active',
                'intent'       => 'proposal',
                'patient'      => ['reference' => "Patient/{$idPasien}"],
                'encounter'    => ['reference' => $encRef],
                'dateTime'     => $iso,
                'orderer'      => ['reference' => "Practitioner/{$idDokter}"],
                'oralDiet'     => [
                    'type' => [[
                        'coding' => [[
                            'system'  => 'http://snomed.info/sct',
                            'code'    => '435801000124108',
                            'display' => 'Therapeutic diet',
                        ]],
                        'text' => $dietNames,
                    ]],
                ],
            ];
            PlaybookHelper::emitModuleItem($this->stateStore, $routeItem, $this->moduleKey(), 'NutritionOrder', 'NutritionOrder', "{$noRawat}|diet|{$tgl}", $payload);
        }
    }
}
