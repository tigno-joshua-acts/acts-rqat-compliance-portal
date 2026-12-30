<?php

declare(strict_types=1);

namespace App\Domain;

use PDO;

final class ComplianceRollupService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly InstrumentEngineService $instrument
    ) {
    }

    /**
     * @param array<string, mixed> $preloadedCapa
     * @return array<string, mixed>
     */
    public function calculateApplicationRollup(int $applicationId, ?array $preloadedCapa = null): array
    {
        $appStmt = $this->pdo->prepare(
            'SELECT application_id, program_code, program_title, stage, status, lead_application_id
             FROM applications WHERE application_id = :id LIMIT 1'
        );
        $appStmt->execute([':id' => $applicationId]);
        $app = $appStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($app)) {
            return [];
        }

        $blockers = $this->instrument->listStatutoryBlockers($applicationId);
        $blkCleared = 0;
        foreach ($blockers as $b) {
            if ((string) $b['effective_status'] === 'CLEARED') {
                $blkCleared++;
            }
        }
        $blkTotal = count($blockers);

        $rows = $this->instrument->listInstrumentRows($applicationId);
        $p1Comp = 0;
        $p1Total = 0;
        $p2Comp = 0;
        $p2Total = 0;
        $needsFixCount = 0;
        $inherited = $app['lead_application_id'] !== null;

        foreach ($rows as $r) {
            $eff = (string) $r['effective_status'];
            if ($eff === 'NOT_COMPLIED') {
                $needsFixCount++;
            }
            if ((string) $r['part_type'] === 'PART_I') {
                $p1Total++;
                if ($eff === 'COMPLIED') {
                    $p1Comp++;
                }
            } else {
                $p2Total++;
                if ($eff === 'COMPLIED') {
                    $p2Comp++;
                }
            }
        }

        $supp = $this->instrument->listSupplementalChecks($applicationId);
        $suppComp = 0;
        foreach ($supp as $s) {
            if ((string) ($s['effective_status'] ?? $s['status'] ?? '') === 'COMPLIED') {
                $suppComp++;
            }
        }
        $suppTotal = count($supp);

        if ($preloadedCapa !== null) {
            $capaTotal = (int) $preloadedCapa['total'];
            $capaComp = (int) $preloadedCapa['complied'];
        } else {
            $capaStmt = $this->pdo->prepare('SELECT mock_status FROM capa_findings WHERE application_id = :id');
            $capaStmt->execute([':id' => $applicationId]);
            $capaRows = $capaStmt->fetchAll(PDO::FETCH_COLUMN);
            $capaTotal = count($capaRows);
            $capaComp = 0;
            foreach ($capaRows as $ms) {
                if ((string) $ms === 'COMPLIED') {
                    $capaComp++;
                }
            }
        }

        $totalItems = $blkTotal + $p1Total + $p2Total + $suppTotal + $capaTotal;
        $totalComplied = $blkCleared + $p1Comp + $p2Comp + $suppComp + $capaComp;

        return [
            'application_id' => $applicationId,
            'program_code' => (string) $app['program_code'],
            'program_title' => (string) $app['program_title'],
            'stage' => (string) $app['stage'],
            'status' => (string) $app['status'],
            'overall_pct' => $this->pct($totalComplied, $totalItems),
            'total_complied' => $totalComplied,
            'total_items' => $totalItems,
            'open_blockers_count' => $blkTotal - $blkCleared,
            'needs_fix_count' => $needsFixCount + ($capaTotal - $capaComp),
            'areas' => [
                'statutory_blockers' => ['complied' => $blkCleared, 'total' => $blkTotal, 'pct' => $this->pct($blkCleared, $blkTotal)],
                'part_1_general' => ['complied' => $p1Comp, 'total' => $p1Total, 'pct' => $this->pct($p1Comp, $p1Total), 'inherited_from_lead' => $inherited],
                'part_2_program' => ['complied' => $p2Comp, 'total' => $p2Total, 'pct' => $this->pct($p2Comp, $p2Total)],
                'supplemental_checks' => ['complied' => $suppComp, 'total' => $suppTotal, 'pct' => $this->pct($suppComp, $suppTotal)],
                'capa_remediation' => ['complied' => $capaComp, 'total' => $capaTotal, 'pct' => $capaTotal === 0 ? 100.0 : $this->pct($capaComp, $capaTotal)],
            ],
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPortfolioRollups(): array
    {
        $ids = $this->pdo->query('SELECT application_id FROM applications ORDER BY application_id ASC')->fetchAll(PDO::FETCH_COLUMN);
        $capaByApp = [];
        foreach ($this->pdo->query("SELECT application_id, COUNT(*) AS total, SUM(CASE WHEN mock_status = 'COMPLIED' THEN 1 ELSE 0 END) AS complied FROM capa_findings GROUP BY application_id")->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $capaByApp[(int) $c['application_id']] = ['total' => (int) $c['total'], 'complied' => (int) $c['complied']];
        }
        $out = [];
        foreach ($ids as $id) {
            $aid = (int) $id;
            $r = $this->calculateApplicationRollup($aid, $capaByApp[$aid] ?? ['total' => 0, 'complied' => 0]);
            if ($r !== []) {
                $out[] = $r;
            }
        }
        return $out;
    }

    private function pct(int $part, int $total): float
    {
        if ($total <= 0) {
            return 0.0;
        }
        return round(($part / $total) * 100, 1);
    }
}
