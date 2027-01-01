<?php
declare(strict_types=1);

namespace App\Domain;

use App\Security\Rbac;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * V4 Unified Compliance Dashboard Service (Asia/Manila deadlines, KPIs, charts,
 * Overseer Attention queue, and role-safe Live Team Insights Feed).
 */
final class DashboardService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<string> $viewerRoles
     * @param array<string, mixed>|null $cycle
     * @return array<string, mixed>
     */
    public function getDashboardData(int $viewerOfficerId, array $viewerRoles, ?array $cycle = null): array
    {
        $isSteering = Rbac::isSteeringCommittee($viewerRoles);
        $cycleSvc = new CycleService($this->pdo);
        $activeCycle = $cycle ?? $cycleSvc->getDefaultCycle();
        $cycleId = (int) $activeCycle['cycle_id'];
        $part1HostId = $cycleSvc->part1SourceCycleId($activeCycle);

        $tz = new DateTimeZone('Asia/Manila');
        $today = new DateTimeImmutable('today', $tz);
        $gateStr = !empty($activeCycle['internal_gate_date']) ? (string) $activeCycle['internal_gate_date'] : '2027-01-09';
        $hardStopStr = !empty($activeCycle['ched_hard_stop_date']) ? (string) $activeCycle['ched_hard_stop_date'] : '2027-01-27';
        $jan9 = new DateTimeImmutable($gateStr, $tz);
        $jan27 = new DateTimeImmutable($hardStopStr, $tz);

        $daysToJan9 = (int) $today->diff($jan9)->format('%r%a');
        $daysToJan27 = (int) $today->diff($jan27)->format('%r%a');

        [$delivWhere, $delivParams] = $this->cycleDeliverableWhere($cycleId, $part1HostId, 'd');

        $totStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND {$delivWhere}");
        $totStmt->execute($delivParams);
        $tot = (int) $totStmt->fetchColumn();

        $finStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.v4_status = 'Finalized' AND {$delivWhere}");
        $finStmt->execute($delivParams);
        $fin = (int) $finStmt->fetchColumn();

        $revStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.v4_status = 'For Review' AND {$delivWhere}");
        $revStmt->execute($delivParams);
        $rev = (int) $revStmt->fetchColumn();

        $drfStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.v4_status = 'Drafting' AND {$delivWhere}");
        $drfStmt->execute($delivParams);
        $drf = (int) $drfStmt->fetchColumn();

        $ptsStmt = $this->pdo->prepare('SELECT COALESCE(SUM(' . str_replace('v4_status', 'd.v4_status', TrackerService::SQL_POINTS_EXPR) . "), 0) FROM v3_deliverables d WHERE d.archived_at IS NULL AND {$delivWhere}");
        $ptsStmt->execute($delivParams);
        $pts = (float) $ptsStmt->fetchColumn();
        $overallPct = $tot > 0 ? round(($pts / $tot) * 100, 1) : 0.0;

        $evalSvc = new EvaluationService($this->pdo);
        $binderStatsStmt = $this->pdo->prepare(
            "SELECT m.program_code,
                    COUNT(DISTINCT m.deliverable_id) AS total_items,
                    COUNT(DISTINCT CASE WHEN bc.in_binder = 1 THEN m.deliverable_id END) AS in_binder_items
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id AND d.archived_at IS NULL
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             LEFT JOIN v4_binder_checks bc ON bc.cycle_id = ? AND bc.deliverable_id = m.deliverable_id AND bc.program_code = m.program_code
             WHERE d.cycle_id = CASE WHEN s.part_type = 'PART_I' THEN ? ELSE ? END
             GROUP BY m.program_code"
        );
        $binderStatsStmt->execute([$cycleId, $part1HostId, $cycleId]);
        $binderMap = [];
        foreach ($binderStatsStmt->fetchAll(PDO::FETCH_ASSOC) as $bs) {
            $binderMap[(string) $bs['program_code']] = [
                'total' => (int) $bs['total_items'],
                'in_binder' => (int) $bs['in_binder_items'],
            ];
        }
        $progExecStmt = $this->pdo->prepare(
            "SELECT m.program_code,
                    COUNT(DISTINCT m.deliverable_id) AS deliv_total,
                    COUNT(DISTINCT CASE WHEN d.v4_status = 'Finalized' THEN m.deliverable_id END) AS deliv_finalized,
                    COUNT(DISTINCT CASE WHEN d.v4_status = 'For Review' THEN m.deliverable_id END) AS deliv_for_review,
                    COUNT(DISTINCT CASE WHEN d.v4_status <> 'Finalized' AND d.target_gate_date <= ? THEN m.deliverable_id END) AS deliv_at_risk
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id AND d.archived_at IS NULL
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             WHERE d.cycle_id = CASE WHEN s.part_type = 'PART_I' THEN ? ELSE ? END
             GROUP BY m.program_code"
        );
        $progExecStmt->execute([$gateStr, $part1HostId, $cycleId]);
        $progExecMap = [];
        foreach ($progExecStmt->fetchAll(PDO::FETCH_ASSOC) as $pe) {
            $progExecMap[(string) $pe['program_code']] = [
                'total' => (int) $pe['deliv_total'],
                'finalized' => (int) $pe['deliv_finalized'],
                'for_review' => (int) $pe['deliv_for_review'],
                'at_risk' => (int) $pe['deliv_at_risk'],
            ];
        }

        $programs = [];
        $submissionReadyCount = 0;
        $binderInSum = 0;
        $binderTotalSum = 0;
        $part1Complied = 0;
        $part1Total = 0;
        $part1Pct = 0.0;
        foreach ($evalSvc->listProgramsForCycle($activeCycle) as $p) {
            $tree = $evalSvc->getProgramEvaluationTree($p, false, $activeCycle);
            $bStat = $binderMap[$p] ?? ['total' => 0, 'in_binder' => 0];
            $bPct = $bStat['total'] > 0 ? round(($bStat['in_binder'] / $bStat['total']) * 100, 1) : 0.0;
            $peStat = $progExecMap[$p] ?? ['total' => 0, 'finalized' => 0, 'for_review' => 0, 'at_risk' => 0];
            $p1 = $tree['parts']['PART_I'] ?? ['complied' => 0, 'total' => 0, 'pct' => 0.0];
            $p2 = $tree['parts']['PART_II'] ?? ['complied' => 0, 'total' => 0, 'pct' => 0.0];
            $part1Complied = (int) $p1['complied'];
            $part1Total = (int) $p1['total'];
            $part1Pct = (float) $p1['pct'];
            $isReady = (int) $tree['total_criteria'] > 0 && (int) $tree['complied_criteria'] === (int) $tree['total_criteria'];
            if ($isReady) {
                $submissionReadyCount++;
            }
            $binderInSum += $bStat['in_binder'];
            $binderTotalSum += $bStat['total'];
            $programs[$p] = [
                'program_code' => $p,
                'pct' => $tree['program_pct'],
                'complied' => $tree['complied_criteria'],
                'total' => $tree['total_criteria'],
                'part1_complied' => (int) $p1['complied'],
                'part1_total' => (int) $p1['total'],
                'part1_pct' => (float) $p1['pct'],
                'part2_complied' => (int) $p2['complied'],
                'part2_total' => (int) $p2['total'],
                'part2_pct' => (float) $p2['pct'],
                'deliv_total' => $peStat['total'],
                'deliv_finalized' => $peStat['finalized'],
                'deliv_for_review' => $peStat['for_review'],
                'deliv_at_risk' => $peStat['at_risk'],
                'binder_in' => $bStat['in_binder'],
                'binder_total' => $bStat['total'],
                'binder_pct' => $bPct,
                'is_submission_ready' => $isReady,
            ];
        }

        // Dynamic Per-Person completion grouped by active Lead PIC (+ Co-PIC & gate risk)
        [$coWhere, $coParams] = $this->cycleDeliverableWhere($cycleId, $part1HostId, 'dc');
        $ppStmt = $this->pdo->prepare(
            "SELECT o.officer_id, o.full_name,
                    COUNT(*) AS total_items,
                    SUM(CASE WHEN d.v4_status = 'Finalized' THEN 1 ELSE 0 END) AS finalized_items,
                    SUM(CASE WHEN d.v4_status = 'For Review' THEN 1 ELSE 0 END) AS review_items,
                    SUM(CASE WHEN d.v4_status = 'Drafting' THEN 1 ELSE 0 END) AS drafting_items,
                    SUM(CASE WHEN d.v4_status <> 'Finalized' AND d.target_gate_date <= ? THEN 1 ELSE 0 END) AS overdue_jan9,
                    (SELECT COUNT(*) FROM v3_deliverables dc WHERE dc.archived_at IS NULL AND dc.co_owner_officer_id = o.officer_id AND {$coWhere}) AS co_owned_items,
                    SUM(CASE d.v4_status WHEN 'Finalized' THEN 1.00 WHEN 'For Review' THEN 0.50 WHEN 'Drafting' THEN 0.25 ELSE 0.00 END) AS earned_points
             FROM v3_deliverables d
             INNER JOIN officers o ON o.officer_id = d.lead_officer_id
             WHERE d.archived_at IS NULL AND {$delivWhere}
             GROUP BY o.officer_id, o.full_name
             ORDER BY earned_points DESC, o.full_name ASC"
        );
        $ppStmt->execute(array_merge([$gateStr], $coParams, $delivParams));
        $perPerson = $ppStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($perPerson as &$pp) {
            $t = (int) $pp['total_items'];
            $p = (float) $pp['earned_points'];
            $pp['pct'] = $t > 0 ? round(($p / $t) * 100, 1) : 0.0;
        }
        unset($pp);

        // Overseer Attention counts
        $blkStmt = $this->pdo->prepare(
            "SELECT COUNT(DISTINCT c.deliverable_id) FROM v4_deliverable_comments c INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id WHERE c.tag = 'Blocker / Issue' AND c.resolved_at IS NULL AND c.archived_at IS NULL AND d.archived_at IS NULL AND {$delivWhere}"
        );
        $blkStmt->execute($delivParams);
        $blockersCount = (int) $blkStmt->fetchColumn();

        $reasStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.reassignment_requested_to_officer_id IS NOT NULL AND {$delivWhere}"
        );
        $reasStmt->execute($delivParams);
        $reassignPending = (int) $reasStmt->fetchColumn();

        $overStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.v4_status <> 'Finalized' AND d.target_gate_date <= ? AND {$delivWhere}"
        );
        $overStmt->execute(array_merge([$gateStr], $delivParams));
        $overdueJan9 = (int) $overStmt->fetchColumn();

        $staleCntStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM v3_deliverables d WHERE d.archived_at IS NULL AND d.v4_status = 'For Review' AND TIMESTAMPDIFF(HOUR, d.portal_updated_at, NOW()) >= 48 AND {$delivWhere}"
        );
        $staleCntStmt->execute($delivParams);
        $staleReview48h = (int) $staleCntStmt->fetchColumn();

        $staleRowsStmt = $this->pdo->prepare(
            "SELECT d.deliverable_id, d.doc_code, d.item_code, d.required_artifact, d.portal_updated_at,
                    TIMESTAMPDIFF(HOUR, d.portal_updated_at, NOW()) AS hours_waiting,
                    o.full_name AS lead_name,
                    (SELECT m.program_code FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS program_code,
                    (SELECT m.section_id FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS section_id
             FROM v3_deliverables d
             LEFT JOIN officers o ON o.officer_id = d.lead_officer_id
             WHERE d.archived_at IS NULL AND d.v4_status = 'For Review' AND {$delivWhere}
             ORDER BY d.portal_updated_at ASC, d.deliverable_id ASC
             LIMIT 5"
        );
        $staleRowsStmt->execute($delivParams);
        $staleReviewRows = $staleRowsStmt->fetchAll(PDO::FETCH_ASSOC);
        $defaultProg = $evalSvc->listProgramsForCycle($activeCycle)[0] ?? 'BSCS';
        foreach ($staleReviewRows as &$sr) {
            $sr['target_url'] = '/criterion?program=' . rawurlencode((string) ($sr['program_code'] ?: $defaultProg))
                . '&section_id=' . (int) ($sr['section_id'] ?: 1)
                . '&cycle_id=' . $cycleId
                . '&source=' . ($isSteering ? 'tracker' : 'evaluation');
        }
        unset($sr);

        $steeringKpis = [];
        $steeringActivity = [];
        if ($isSteering) {
            $openInStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM v4_deliverable_comments c INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL WHERE c.archived_at IS NULL AND c.tag IN ('Review Insight', 'Blocker / Issue') AND c.resolved_at IS NULL AND {$delivWhere}"
            );
            $openInStmt->execute($delivParams);
            $openInsights = (int) $openInStmt->fetchColumn();

            $resInStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM v4_deliverable_comments c INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL WHERE c.archived_at IS NULL AND c.tag IN ('Review Insight', 'Blocker / Issue') AND c.resolved_at IS NOT NULL AND {$delivWhere}"
            );
            $resInStmt->execute($delivParams);
            $resolvedInsights = (int) $resInStmt->fetchColumn();

            $stActStmt = $this->pdo->prepare(
                "SELECT o.officer_id, o.full_name,
                        SUM(CASE WHEN c.tag = 'Review Insight' THEN 1 ELSE 0 END) AS review_insights,
                        SUM(CASE WHEN c.tag = 'Blocker / Issue' THEN 1 ELSE 0 END) AS blockers_flagged,
                        SUM(CASE WHEN c.tag = 'System Audit' AND c.body LIKE 'Resolved finding%' THEN 1 ELSE 0 END) AS findings_resolved,
                        SUM(CASE WHEN c.tag = 'System Audit' THEN 1 ELSE 0 END) AS audit_actions,
                        SUM(CASE WHEN c.tag IN ('Review Insight', 'Blocker / Issue', 'System Audit') THEN 1 ELSE 0 END) AS total_actions
                 FROM officers o
                 LEFT JOIN v4_deliverable_comments c ON c.officer_id = o.officer_id AND c.archived_at IS NULL
                    AND EXISTS (SELECT 1 FROM v3_deliverables d WHERE d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL AND {$delivWhere})
                 WHERE o.is_active = 1
                   AND EXISTS (
                       SELECT 1 FROM officer_roles r
                       WHERE r.officer_id = o.officer_id
                         AND r.role_code IN ('CHAIRPERSON', 'LINE_VP', 'DEAN', 'SECRETARIAT', 'ADMIN', 'SUPER_ADMIN', 'MIS_ADMIN', 'CO_CHAIR_DEAN')
                   )
                 GROUP BY o.officer_id, o.full_name
                 ORDER BY total_actions DESC, o.full_name ASC"
            );
            $stActStmt->execute($delivParams);
            $steeringActivity = $stActStmt->fetchAll(PDO::FETCH_ASSOC);
            $slaCompliancePct = $rev > 0 ? round((($rev - $staleReview48h) / $rev) * 100, 1) : 100.0;
            $totalFindings = $openInsights + $resolvedInsights;
            $resolutionRatePct = $totalFindings > 0 ? round(($resolvedInsights / $totalFindings) * 100, 1) : 100.0;

            $progFindingsStmt = $this->pdo->prepare(
                "SELECT m.program_code,
                        COUNT(DISTINCT CASE WHEN c.resolved_at IS NULL THEN c.comment_id END) AS open_findings
                 FROM v4_deliverable_comments c
                 INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL
                 INNER JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
                 INNER JOIN instrument_sections s ON s.section_id = m.section_id
                 WHERE c.archived_at IS NULL
                   AND c.tag IN ('Review Insight', 'Blocker / Issue')
                   AND d.cycle_id = CASE WHEN s.part_type = 'PART_I' THEN ? ELSE ? END
                 GROUP BY m.program_code"
            );
            $progFindingsStmt->execute([$part1HostId, $cycleId]);
            $progOpenFindings = [];
            foreach ($progFindingsStmt->fetchAll(PDO::FETCH_ASSOC) as $pf) {
                $progOpenFindings[(string) $pf['program_code']] = (int) $pf['open_findings'];
            }
            $progReviewQueue = [];
            foreach ($programs as $pCode => $pInfo) {
                $progReviewQueue[] = [
                    'program_code' => $pCode,
                    'for_review' => (int) ($pInfo['deliv_for_review'] ?? 0),
                    'finalized' => (int) ($pInfo['deliv_finalized'] ?? 0),
                    'total' => (int) ($pInfo['deliv_total'] ?? 0),
                    'open_findings' => (int) ($progOpenFindings[$pCode] ?? 0),
                    'at_risk' => (int) ($pInfo['deliv_at_risk'] ?? 0),
                ];
            }

            $steeringKpis = [
                'awaiting_review' => $rev,
                'stale_review_48h' => $staleReview48h,
                'sla_compliance_pct' => $slaCompliancePct,
                'open_insights' => $openInsights,
                'resolved_insights' => $resolvedInsights,
                'resolution_rate_pct' => $resolutionRatePct,
                'reassignment_requests' => $reassignPending,
                'program_review_queue' => $progReviewQueue,
            ];
        }

        // Live Team Insights Feed with role-safe deep links (deduplicated by tag + body)
        $feedStmt = $this->pdo->prepare(
            "SELECT c.comment_id, c.deliverable_id, c.officer_id, c.tag, c.body, c.created_at, c.resolved_at,
                    o.full_name AS author_name, d.doc_code, d.item_code, d.lead_officer_id, d.co_owner_officer_id,
                    (SELECT m.program_code FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS program_code,
                    (SELECT m.section_id FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS section_id
             FROM v4_deliverable_comments c
             INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL
             LEFT JOIN officers o ON o.officer_id = c.officer_id
             WHERE c.archived_at IS NULL AND {$delivWhere}
             ORDER BY c.created_at DESC, c.comment_id DESC
             LIMIT 60"
        );
        $feedStmt->execute($delivParams);
        $rawFeedRows = $feedStmt->fetchAll(PDO::FETCH_ASSOC);

        $feedRows = [];
        $seenFeed = [];
        foreach ($rawFeedRows as $fr) {
            $fk = (string) $fr['tag'] . '|' . strtolower(trim((string) $fr['body']));
            if (isset($seenFeed[$fk])) {
                continue;
            }
            $seenFeed[$fk] = true;
            $prog = (string) ($fr['program_code'] ?: 'BSCS');
            $secId = (int) ($fr['section_id'] ?: 1);
            $isOwn = (int) $fr['lead_officer_id'] === $viewerOfficerId || (int) ($fr['co_owner_officer_id'] ?? 0) === $viewerOfficerId;
            $src = ($isOwn || $isSteering) ? 'tracker' : 'evaluation';
            $fr['target_url'] = '/criterion?program=' . rawurlencode($prog) . '&section_id=' . $secId . '&source=' . $src;
            $feedRows[] = $fr;
            if (count($feedRows) >= 20) {
                break;
            }
        }

        return [
            'cycle' => $activeCycle,
            'is_steering' => $isSteering,
            'overall_total' => $tot,
            'overall_finalized' => $fin,
            'overall_for_review' => $rev,
            'overall_drafting' => $drf,
            'overall_pct' => $overallPct,
            'days_to_jan9' => $daysToJan9,
            'days_to_jan27' => $daysToJan27,
            'programs' => $programs,
            'program_readiness_summary' => [
                'submission_ready_programs' => $submissionReadyCount,
                'total_programs' => count($programs),
                'part1_complied' => $part1Complied,
                'part1_total' => $part1Total,
                'part1_pct' => $part1Pct,
                'binder_overall_pct' => $binderTotalSum > 0 ? round(($binderInSum / $binderTotalSum) * 100, 1) : 0.0,
                'binder_in_total' => $binderInSum,
                'binder_items_total' => $binderTotalSum,
                'at_risk_total' => $overdueJan9,
            ],
            'per_person' => $perPerson,
            'priority_tasks' => (new TrackerService($this->pdo))->topPriorityTasks($viewerOfficerId, 3, $activeCycle),
            'overseer_attention' => [
                'awaiting_review' => $rev,
                'blockers' => $blockersCount,
                'reassignment_requests' => $reassignPending,
                'due_jan9' => $overdueJan9,
            ],
            'gate_sla' => [
                'stale_review_48h' => $staleReview48h,
                'stale_review_list' => $staleReviewRows,
                'jan9_at_risk' => $overdueJan9,
            ],
            'steering_kpis' => $steeringKpis,
            'steering_activity' => $steeringActivity,
            'insights_feed' => $feedRows,
        ];
    }

    /**
     * @return array{0: string, 1: list<int>}
     */
    private function cycleDeliverableWhere(int $cycleId, int $part1HostId, string $alias = 'd'): array
    {
        if ($part1HostId === $cycleId) {
            return ["{$alias}.cycle_id = ?", [$cycleId]];
        }
        return [
            "(({$alias}.cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map m_p2 INNER JOIN instrument_sections s_p2 ON s_p2.section_id = m_p2.section_id WHERE m_p2.deliverable_id = {$alias}.deliverable_id AND s_p2.part_type = 'PART_II'))
              OR ({$alias}.cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map m_p1 INNER JOIN instrument_sections s_p1 ON s_p1.section_id = m_p1.section_id WHERE m_p1.deliverable_id = {$alias}.deliverable_id AND s_p1.part_type = 'PART_I')))",
            [$cycleId, $part1HostId],
        ];
    }
}
