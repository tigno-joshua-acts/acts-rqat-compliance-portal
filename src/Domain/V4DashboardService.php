<?php
declare(strict_types=1);

namespace App\Domain;

use App\Security\V4Rbac;
use DateTimeImmutable;
use DateTimeZone;
use PDO;

/**
 * V4 Unified Compliance Dashboard Service (Asia/Manila deadlines, KPIs, charts,
 * Overseer Attention queue, and role-safe Live Team Insights Feed).
 */
final class V4DashboardService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<string> $viewerRoles
     * @return array<string, mixed>
     */
    public function getDashboardData(int $viewerOfficerId, array $viewerRoles): array
    {
        $isSteering = V4Rbac::isSteeringCommittee($viewerRoles);
        $tz = new DateTimeZone('Asia/Manila');
        $today = new DateTimeImmutable('today', $tz);
        $jan9 = new DateTimeImmutable('2027-01-09', $tz);
        $jan27 = new DateTimeImmutable('2027-01-27', $tz);

        $daysToJan9 = (int) $today->diff($jan9)->format('%r%a');
        $daysToJan27 = (int) $today->diff($jan27)->format('%r%a');

        $tot = (int) $this->pdo->query('SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL')->fetchColumn();
        $fin = (int) $this->pdo->query("SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL AND v4_status = 'Finalized'")->fetchColumn();
        $rev = (int) $this->pdo->query("SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL AND v4_status = 'For Review'")->fetchColumn();
        $drf = (int) $this->pdo->query("SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL AND v4_status = 'Drafting'")->fetchColumn();
        $pts = (float) $this->pdo->query('SELECT COALESCE(SUM(' . V4TrackerService::SQL_POINTS_EXPR . '), 0) FROM v3_deliverables WHERE archived_at IS NULL')->fetchColumn();
        $overallPct = $tot > 0 ? round(($pts / $tot) * 100, 1) : 0.0;

        $evalSvc = new V4EvaluationService($this->pdo);
        $programs = [];
        foreach (V4EvaluationService::PROGRAMS as $p) {
            $tree = $evalSvc->getProgramEvaluationTree($p);
            $programs[$p] = [
                'program_code' => $p,
                'pct' => $tree['program_pct'],
                'complied' => $tree['complied_criteria'],
                'total' => $tree['total_criteria'],
            ];
        }

        // Dynamic Per-Person completion grouped by active Lead PIC
        $perPerson = $this->pdo->query(
            "SELECT o.officer_id, o.full_name,
                    COUNT(*) AS total_items,
                    SUM(CASE WHEN d.v4_status = 'Finalized' THEN 1 ELSE 0 END) AS finalized_items,
                    SUM(CASE WHEN d.v4_status = 'For Review' THEN 1 ELSE 0 END) AS review_items,
                    SUM(CASE d.v4_status WHEN 'Finalized' THEN 1.00 WHEN 'For Review' THEN 0.50 WHEN 'Drafting' THEN 0.25 ELSE 0.00 END) AS earned_points
             FROM v3_deliverables d
             INNER JOIN officers o ON o.officer_id = d.lead_officer_id
             WHERE d.archived_at IS NULL
             GROUP BY o.officer_id, o.full_name
             ORDER BY earned_points DESC, o.full_name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($perPerson as &$pp) {
            $t = (int) $pp['total_items'];
            $p = (float) $pp['earned_points'];
            $pp['pct'] = $t > 0 ? round(($p / $t) * 100, 1) : 0.0;
        }
        unset($pp);

        // Overseer Attention counts
        $blockersCount = (int) $this->pdo->query(
            "SELECT COUNT(DISTINCT c.deliverable_id) FROM v4_deliverable_comments c INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id WHERE c.tag = 'Blocker / Issue' AND c.resolved_at IS NULL AND c.archived_at IS NULL AND d.archived_at IS NULL"
        )->fetchColumn();
        $reassignPending = (int) $this->pdo->query(
            'SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL AND reassignment_requested_to_officer_id IS NOT NULL'
        )->fetchColumn();
        $overdueJan9 = (int) $this->pdo->query(
            "SELECT COUNT(*) FROM v3_deliverables WHERE archived_at IS NULL AND v4_status <> 'Finalized' AND target_gate_date <= '2027-01-09'"
        )->fetchColumn();

        // Live Team Insights Feed with role-safe deep links (deduplicated by tag + body)
        $rawFeedRows = $this->pdo->query(
            "SELECT c.comment_id, c.deliverable_id, c.tag, c.body, c.created_at, c.resolved_at,
                    o.full_name AS author_name, d.doc_code, d.item_code, d.lead_officer_id, d.co_owner_officer_id,
                    (SELECT m.program_code FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS program_code,
                    (SELECT m.section_id FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id LIMIT 1) AS section_id
             FROM v4_deliverable_comments c
             INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id AND d.archived_at IS NULL
             LEFT JOIN officers o ON o.officer_id = c.officer_id
             WHERE c.archived_at IS NULL
             ORDER BY c.created_at DESC, c.comment_id DESC
             LIMIT 60"
        )->fetchAll(PDO::FETCH_ASSOC);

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
            'is_steering' => $isSteering,
            'overall_total' => $tot,
            'overall_finalized' => $fin,
            'overall_for_review' => $rev,
            'overall_drafting' => $drf,
            'overall_pct' => $overallPct,
            'days_to_jan9' => $daysToJan9,
            'days_to_jan27' => $daysToJan27,
            'programs' => $programs,
            'per_person' => $perPerson,
            'priority_tasks' => (new V4TrackerService($this->pdo))->topPriorityTasks($viewerOfficerId, 3),
            'overseer_attention' => [
                'awaiting_review' => $rev,
                'blockers' => $blockersCount,
                'reassignment_requests' => $reassignPending,
                'due_jan9' => $overdueJan9,
            ],
            'insights_feed' => $feedRows,
        ];
    }
}
