<?php
declare(strict_types=1);

namespace App\Domain;

use App\Security\V4Rbac;
use PDO;
use RuntimeException;

/**
 * V4 Per-Program Evaluation Tool & Unified Area Focus Workbench Service.
 */
final class V4EvaluationService
{
    public const PROGRAMS = ['BSCS', 'BSEMC', 'BSIS'];

    private const OFFICIAL_AREA_LABELS = [
        'APPLICATION' => 'APPLICATION',
        'ESTABLISHMENT' => 'ESTABLISHMENT',
        'SITE_OWNERSHIP' => 'SITE OWNERSHIP',
        'OCCUPANCY_AND_SAFETY_PERMITS' => 'OCCUPANCY AND SAFETY PERMITS',
        'FEASIBILITY' => 'FEASIBILITY',
        'OTHER_OPERATIONAL_ASPECTS' => 'OTHER OPERATIONAL ASPECTS',
        'TUITION_AND_OTHER_FEES' => 'TUITION AND OTHER FEES',
        'LIBRARY_CMO_22_S2021' => 'LIBRARY (CMO NO. 22 S. 2021)',
        'GUIDANCE_AND_SAS_CMO_09_S2013' => 'GUIDANCE SERVICES (CMO No. 9, s. 2013)',
        'PAYMENT' => 'PAYMENT',
        'ADMINISTRATION' => 'ADMINISTRATION',
        'FACULTY' => 'FACULTY',
        'QUALIFICATIONS_OF_FACULTY' => 'QUALIFICATIONS OF FACULTY',
        'LOAD' => 'LOAD',
        'FACULTY_SUPPORT' => 'FACULTY SUPPORT',
        'CURRICULUM' => 'CURRICULUM',
        'ADDITIONAL_MATH_REQUIREMENT' => 'ADDITIONAL MATH REQUIREMENT',
        'PRACTICUM_OJT' => 'PRACTICUM/OJT',
        'THESIS_CAPSTONE_AND_OBE_SYLLABI' => 'THESIS / CAPSTONE PROJECT (6 units)',
        'LABORATORY' => 'Laboratory (CMO 25 S. 2015)',
        'COMPLIANCE_OF_HEIS_OBE_ISA' => 'Compliance of HEIs',
        'IPR_POLICY' => 'Presence of Intellectual Property Rights Policy',
    ];

    public static function officialAreaLabel(string $sectionCode): string
    {
        $key = strtoupper(trim($sectionCode));
        return self::OFFICIAL_AREA_LABELS[$key] ?? str_replace('_', ' ', $key);
    }

    /**
     * Program-specific RQAT Evaluation Team signatories verified from the official CHED-NCR Evaluation Tools.
     *
     * @return array{0: string, 1: string}
     */
    public static function programEvaluators(string $programCode): array
    {
        return match (strtoupper(trim($programCode))) {
            'BSCS' => ['DR. ARLENE R. CABALLERO', 'DR. REJAN L. TADEO'],
            'BSIS' => ['DR. ARLENE R. CABALLERO', 'MR. EDWARD D. BUSTILLOS'],
            default => ['MR. EDWARD D. BUSTILLOS', 'DR. REJAN L. TADEO'],
        };
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getProgramEvaluationTree(string $programCode, bool $showArchived = false): array
    {
        $prog = strtoupper(trim($programCode));
        if (!in_array($prog, self::PROGRAMS, true)) {
            $prog = 'BSCS';
        }

        $appId = $this->findApplicationId($prog);

        $sql = "SELECT s.section_id, s.part_type, s.section_code, s.section_order, s.title, s.governing_basis,
                       COALESCE(r.status, 'PENDING') AS status,
                       COALESCE(r.is_auto_calculated, 0) AS is_auto_calculated,
                       COALESCE(r.row_version, 1) AS row_version,
                       COALESCE(r.evidence_notes, '') AS evidence_notes
                FROM instrument_sections s
                LEFT JOIN application_instrument_rows r
                    ON r.section_id = s.section_id AND r.application_id = ?
                ORDER BY s.part_type ASC, s.section_order ASC";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$appId]);
        $sections = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Count linked deliverables & weighted points by status per section for this program
        $cntStmt = $this->pdo->prepare(
            "SELECT m.section_id,
                    COUNT(*) AS total_links,
                    SUM(CASE WHEN d.v4_status = 'Finalized' THEN 1 ELSE 0 END) AS finalized_links,
                    SUM(CASE WHEN d.v4_status = 'For Review' THEN 1 ELSE 0 END) AS review_links,
                    SUM(CASE WHEN d.v4_status = 'Drafting' THEN 1 ELSE 0 END) AS drafting_links,
                    SUM(CASE d.v4_status WHEN 'Finalized' THEN 1.00 WHEN 'For Review' THEN 0.50 WHEN 'Drafting' THEN 0.25 ELSE 0.00 END) AS earned_points
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE m.program_code = ? AND d.archived_at IS NULL
             GROUP BY m.section_id"
        );
        $cntStmt->execute([$prog]);
        $countsBySec = [];
        foreach ($cntStmt->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $countsBySec[(int) $c['section_id']] = $c;
        }

        $parts = [
            'PART_I' => ['label' => 'Part I: General Requirements (CMO No. 40, s. 2008)', 'rows' => [], 'complied' => 0, 'total' => 0, 'pct_sum' => 0.0, 'pct' => 0.0],
            'PART_II' => ['label' => 'Part II: Program Requirements', 'rows' => [], 'complied' => 0, 'total' => 0, 'pct_sum' => 0.0, 'pct' => 0.0],
        ];
        $statutoryBlockers = [];

        $totalCrit = 0;
        $compliedCrit = 0;
        $progPctSum = 0.0;
        foreach ($sections as $sec) {
            $sid = (int) $sec['section_id'];
            $pt = (string) $sec['part_type'];
            $c = $countsBySec[$sid] ?? ['total_links' => 0, 'finalized_links' => 0, 'review_links' => 0, 'drafting_links' => 0, 'earned_points' => 0.0];
            $sec['total_links'] = (int) $c['total_links'];
            $sec['finalized_links'] = (int) $c['finalized_links'];
            $sec['review_links'] = (int) $c['review_links'];
            $sec['drafting_links'] = (int) $c['drafting_links'];
            $sec['earned_points'] = (float) $c['earned_points'];
            $sec['pct'] = $sec['total_links'] > 0
                ? round(($sec['earned_points'] / $sec['total_links']) * 100, 1)
                : ((string) $sec['status'] === 'COMPLIED' ? 100.0 : ((string) $sec['status'] === 'IN_PROGRESS' ? 50.0 : 0.0));
            $sec['display_status'] = match ((string) $sec['status']) {
                'COMPLIED' => 'Complied',
                'IN_PROGRESS' => 'In Progress',
                'NOT_COMPLIED' => 'Not Complied',
                default => 'Pending',
            };

            if (str_starts_with((string) $sec['section_code'], 'SB-')) {
                $statutoryBlockers[] = $sec;
                continue;
            }

            $parts[$pt]['rows'][] = $sec;
            $parts[$pt]['total']++;
            $parts[$pt]['pct_sum'] += $sec['pct'];
            $totalCrit++;
            $progPctSum += $sec['pct'];
            if ((string) $sec['status'] === 'COMPLIED') {
                $parts[$pt]['complied']++;
                $compliedCrit++;
            }
        }

        foreach ($parts as &$part) {
            $part['pct'] = $part['total'] > 0 ? round($part['pct_sum'] / $part['total'], 1) : 0.0;
            unset($part['pct_sum']);
        }
        unset($part);

        return [
            'program_code' => $prog,
            'application_id' => $appId,
            'total_criteria' => $totalCrit,
            'complied_criteria' => $compliedCrit,
            'program_pct' => $totalCrit > 0 ? round($progPctSum / $totalCrit, 1) : 0.0,
            'parts' => $parts,
            'statutory_blockers' => $statutoryBlockers,
            'deliverables_by_section' => $this->getProgramDeliverablesBySection($prog, $showArchived),
        ];
    }

    /**
     * @return array<int, list<array<string, mixed>>>
     */
    public function getProgramDeliverablesBySection(string $programCode, bool $showArchived = false): array
    {
        $archClause = $showArchived ? '' : ' AND d.archived_at IS NULL';
        $stmt = $this->pdo->prepare(
            "SELECT m.section_id, d.*, o.full_name AS lead_name, co.full_name AS co_owner_name, rr.full_name AS requested_to_name, rrc.full_name AS requested_co_owner_name,
                    COALESCE(bc.in_binder, 0) AS in_binder, bc.checked_at AS binder_checked_at, bco.full_name AS binder_checked_by
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             INNER JOIN officers o ON o.officer_id = d.lead_officer_id
             LEFT JOIN officers co ON co.officer_id = d.co_owner_officer_id
             LEFT JOIN officers rr ON rr.officer_id = d.reassignment_requested_to_officer_id
             LEFT JOIN officers rrc ON rrc.officer_id = d.reassignment_requested_co_owner_officer_id
             LEFT JOIN v4_binder_checks bc ON bc.deliverable_id = d.deliverable_id AND bc.program_code = m.program_code
             LEFT JOIN officers bco ON bco.officer_id = bc.checked_by_officer_id
             WHERE m.program_code = ?{$archClause}
             ORDER BY (d.archived_at IS NOT NULL) ASC, (d.task_type = 'EXECUTION') ASC, d.doc_code ASC, d.item_code ASC, d.deliverable_id ASC"
        );
        $stmt->execute([$programCode]);
        $rows = $this->attachMappedSectionIds($stmt->fetchAll(PDO::FETCH_ASSOC));
        $grouped = [];
        foreach ($rows as $r) {
            $grouped[(int) $r['section_id']][] = $r;
        }
        return $grouped;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private function attachMappedSectionIds(array $rows): array
    {
        if ($rows === []) {
            return [];
        }
        $ids = array_values(array_unique(array_map(static fn (array $r): int => (int) $r['deliverable_id'], $rows)));
        $in = implode(',', array_fill(0, count($ids), '?'));
        $mStmt = $this->pdo->prepare("SELECT deliverable_id, section_id FROM v4_deliverable_criteria_map WHERE deliverable_id IN ($in) ORDER BY section_id ASC");
        $mStmt->execute($ids);
        $map = [];
        foreach ($mStmt->fetchAll(PDO::FETCH_ASSOC) as $mr) {
            $did = (int) $mr['deliverable_id'];
            $sid = (int) $mr['section_id'];
            if (!isset($map[$did])) {
                $map[$did] = [];
            }
            if (!in_array($sid, $map[$did], true)) {
                $map[$did][] = $sid;
            }
        }
        foreach ($rows as &$r) {
            $r['mapped_section_ids'] = $map[(int) $r['deliverable_id']] ?? [];
        }
        unset($r);
        return $rows;
    }

    /**
     * Unified Area Focus Workbench data shared by /tracker and /evaluation-tool.
     *
     * @param list<string> $viewerRoles
     * @return array<string, mixed>
     */
    public function getCriterionWorkbench(
        string $programCode,
        int $sectionId,
        int $viewerOfficerId,
        array $viewerRoles,
        string $source = 'evaluation',
        bool $showArchived = false
    ): array {
        $prog = in_array(strtoupper($programCode), self::PROGRAMS, true) ? strtoupper($programCode) : 'BSCS';
        $isSteering = V4Rbac::isSteeringCommittee($viewerRoles);
        $appId = $this->findApplicationId($prog);

        $secStmt = $this->pdo->prepare(
            "SELECT s.*, COALESCE(r.status, 'PENDING') AS status,
                    COALESCE(r.is_auto_calculated, 0) AS is_auto_calculated,
                    COALESCE(r.row_version, 1) AS row_version,
                    COALESCE(r.evidence_notes, '') AS evidence_notes
             FROM instrument_sections s
             LEFT JOIN application_instrument_rows r ON r.section_id = s.section_id AND r.application_id = ?
             WHERE s.section_id = ?"
        );
        $secStmt->execute([$appId, $sectionId]);
        $criterion = $secStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($criterion)) {
            throw new RuntimeException('Criterion section not found.', 404);
        }

        // Next / prev section in program (excluding SB-01..SB-07)
        $ordered = $this->pdo->query("SELECT section_id FROM instrument_sections WHERE section_code NOT LIKE 'SB-%' ORDER BY part_type ASC, section_order ASC")->fetchAll(PDO::FETCH_COLUMN);
        $pos = array_search((string) $sectionId, array_map('strval', $ordered), true);
        $prevSecId = ($pos !== false && isset($ordered[$pos - 1])) ? (int) $ordered[$pos - 1] : null;
        $nextSecId = ($pos !== false && isset($ordered[$pos + 1])) ? (int) $ordered[$pos + 1] : null;

        // Linked deliverables (scoped to viewer if source=tracker and regular PIC)
        $where = 'm.program_code = ? AND m.section_id = ?';
        if (!($showArchived && $isSteering)) {
            $where .= ' AND d.archived_at IS NULL';
        }
        $params = [$prog, $sectionId];
        if ($source === 'tracker' && !$isSteering) {
            $where .= ' AND (d.lead_officer_id = ? OR d.co_owner_officer_id = ?)';
            $params[] = $viewerOfficerId;
            $params[] = $viewerOfficerId;
        }

        $dStmt = $this->pdo->prepare(
            "SELECT d.*, o.full_name AS lead_name, co.full_name AS co_owner_name, rr.full_name AS requested_to_name, rrc.full_name AS requested_co_owner_name,
                    COALESCE(bc.in_binder, 0) AS in_binder, bc.checked_at AS binder_checked_at, bco.full_name AS binder_checked_by
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             INNER JOIN officers o ON o.officer_id = d.lead_officer_id
             LEFT JOIN officers co ON co.officer_id = d.co_owner_officer_id
             LEFT JOIN officers rr ON rr.officer_id = d.reassignment_requested_to_officer_id
             LEFT JOIN officers rrc ON rrc.officer_id = d.reassignment_requested_co_owner_officer_id
             LEFT JOIN v4_binder_checks bc ON bc.deliverable_id = d.deliverable_id AND bc.program_code = m.program_code
             LEFT JOIN officers bco ON bco.officer_id = bc.checked_by_officer_id
             WHERE $where
             ORDER BY (d.task_type = 'EXECUTION') ASC, d.doc_code ASC, d.item_code ASC, d.deliverable_id ASC"
        );
        $dStmt->execute($params);
        $tasks = $this->attachMappedSectionIds($dStmt->fetchAll(PDO::FETCH_ASSOC));

        $delivIds = array_map(static fn (array $t): int => (int) $t['deliverable_id'], $tasks);
        $comments = [];
        $findings = [];
        $findingsByDeliverable = [];
        $commentsByDeliverable = [];
        $openFindingsCount = 0;
        $resolvedFindingsCount = 0;
        $archivedFindingsCount = 0;
        if ($delivIds !== []) {
            $in = implode(',', array_fill(0, count($delivIds), '?'));
            $archFilter = ($showArchived && $isSteering) ? '' : ' AND c.archived_at IS NULL';
            $cStmt = $this->pdo->prepare(
                "SELECT c.*, o.full_name AS author_name, ro.full_name AS resolved_by_name, d.doc_code, d.item_code, d.required_artifact
                 FROM v4_deliverable_comments c
                 INNER JOIN v3_deliverables d ON d.deliverable_id = c.deliverable_id
                 LEFT JOIN officers o ON o.officer_id = c.officer_id
                 LEFT JOIN officers ro ON ro.officer_id = c.resolved_by_officer_id
                 WHERE c.deliverable_id IN ($in){$archFilter}
                 ORDER BY (c.archived_at IS NOT NULL) ASC, (c.resolved_at IS NOT NULL) ASC, c.created_at DESC, c.comment_id DESC"
            );
            $cStmt->execute($delivIds);
            $deduped = [];
            foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $cm) {
                $cmDid = (int) $cm['deliverable_id'];
                if (in_array((string) $cm['tag'], ['Review Insight', 'Blocker / Issue'], true)) {
                    $findingsByDeliverable[$cmDid][] = $cm;
                } else {
                    $commentsByDeliverable[$cmDid][] = $cm;
                }

                $stateKey = !empty($cm['archived_at']) ? 'archived' : (empty($cm['resolved_at']) ? 'open' : 'resolved');
                $key = $stateKey . '|' . (string) $cm['tag'] . '|' . strtolower(trim((string) $cm['body']));
                if (!isset($deduped[$key])) {
                    $cm['_base_code'] = (string) ($cm['doc_code'] ?: $cm['item_code']);
                    $cm['_extra_cnt'] = 0;
                    $deduped[$key] = $cm;
                } else {
                    $deduped[$key]['_extra_cnt']++;
                    $deduped[$key]['doc_code'] = $deduped[$key]['_base_code'] . ' (+' . $deduped[$key]['_extra_cnt'] . ' more)';
                }
            }
            foreach ($deduped as $cm) {
                unset($cm['_base_code'], $cm['_extra_cnt']);
                if (in_array((string) $cm['tag'], ['Review Insight', 'Blocker / Issue'], true)) {
                    $findings[] = $cm;
                    if (!empty($cm['archived_at'])) {
                        $archivedFindingsCount++;
                    } elseif (empty($cm['resolved_at'])) {
                        $openFindingsCount++;
                    } else {
                        $resolvedFindingsCount++;
                    }
                } else {
                    $comments[] = $cm;
                }
            }
        }

        $finalized = 0;
        $earnedPoints = 0.0;
        foreach ($tasks as $t) {
            $earnedPoints += V4TrackerService::statusPoints((string) $t['v4_status']);
            if ((string) $t['v4_status'] === 'Finalized') {
                $finalized++;
            }
        }

        return [
            'program_code' => $prog,
            'source' => $source === 'tracker' ? 'tracker' : 'evaluation',
            'is_steering' => $isSteering,
            'criterion' => $criterion,
            'prev_section_id' => $prevSecId,
            'next_section_id' => $nextSecId,
            'tasks' => $tasks,
            'task_total' => count($tasks),
            'task_finalized' => $finalized,
            'task_pct' => count($tasks) > 0 ? round(($earnedPoints / count($tasks)) * 100, 1) : 0.0,
            'pinned_findings' => $findings,
            'open_findings_count' => $openFindingsCount,
            'resolved_findings_count' => $resolvedFindingsCount,
            'archived_findings_count' => $archivedFindingsCount,
            'comments' => $comments,
            'findings_by_deliverable' => $findingsByDeliverable,
            'comments_by_deliverable' => $commentsByDeliverable,
            'officers' => (new V4TrackerService($this->pdo))->listActiveOfficers(),
            'all_deliverables' => $isSteering
                ? $this->pdo->query('SELECT deliverable_id, doc_code, item_code, required_artifact FROM v3_deliverables WHERE archived_at IS NULL ORDER BY deliverable_id ASC')->fetchAll(PDO::FETCH_ASSOC)
                : [],
        ];
    }

    /**
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function linkDeliverable(int $deliverableId, string $programCode, int $sectionId, string $action, array $actorRoles): array
    {
        if (!V4Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can link or unlink deliverables.', 403);
        }
        $prog = strtoupper(trim($programCode));
        if (!in_array($prog, self::PROGRAMS, true) || $deliverableId <= 0 || $sectionId <= 0) {
            throw new RuntimeException('Invalid program, deliverable, or section.', 422);
        }

        if ($action === 'unlink') {
            $this->pdo->prepare(
                'DELETE FROM v4_deliverable_criteria_map WHERE deliverable_id = ? AND program_code = ? AND section_id = ?'
            )->execute([$deliverableId, $prog, $sectionId]);

            $remStmt = $this->pdo->prepare(
                'SELECT COUNT(*) FROM v4_deliverable_criteria_map m INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id WHERE m.program_code = ? AND m.section_id = ? AND d.archived_at IS NULL'
            );
            $remStmt->execute([$prog, $sectionId]);
            if ((int) $remStmt->fetchColumn() === 0) {
                $appId = $this->findApplicationId($prog);
                $this->pdo->prepare(
                    "UPDATE application_instrument_rows
                     SET is_auto_calculated = 0, status = 'PENDING', row_version = row_version + 1
                     WHERE application_id = ? AND section_id = ?"
                )->execute([$appId, $sectionId]);
            } else {
                (new V4TrackerService($this->pdo))->recalculateMappedCriteriaForDeliverable($deliverableId);
            }
        } else {
            $this->pdo->prepare(
                'INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, ?, ?)'
            )->execute([$deliverableId, $prog, $sectionId]);
            (new V4TrackerService($this->pdo))->recalculateMappedCriteriaForDeliverable($deliverableId);
        }

        return $this->getProgramEvaluationTree($prog);
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateStandaloneCriterion(string $programCode, int $sectionId, int $actorId, array $actorRoles, array $payload): array
    {
        if (!V4Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can update evaluator observations or standalone criteria.', 403);
        }
        $prog = strtoupper(trim($programCode));
        $appId = $this->findApplicationId($prog);
        $expectedVersion = (int) ($payload['row_version'] ?? 1);

        $curStmt = $this->pdo->prepare(
            'SELECT status, is_auto_calculated, row_version FROM application_instrument_rows WHERE application_id = ? AND section_id = ?'
        );
        $curStmt->execute([$appId, $sectionId]);
        $cur = $curStmt->fetch(PDO::FETCH_ASSOC);

        if (!is_array($cur)) {
            $this->pdo->prepare(
                "INSERT INTO application_instrument_rows (application_id, section_id, status, severity, is_auto_calculated, row_version)
                 VALUES (?, ?, 'PENDING', 'NONE', 0, 1)"
            )->execute([$appId, $sectionId]);
            $cur = ['status' => 'PENDING', 'is_auto_calculated' => 0, 'row_version' => 1];
        }

        if ((int) $cur['row_version'] !== $expectedVersion) {
            throw new RuntimeException('Criterion updated by another reviewer — reload workbench.', 409);
        }

        $notes = substr(trim((string) ($payload['evidence_notes'] ?? '')), 0, 2000);
        $nextStatus = (string) $cur['status'];
        if ((int) $cur['is_auto_calculated'] === 0 && !empty($payload['status'])) {
            $cand = strtoupper(trim((string) $payload['status']));
            if (in_array($cand, ['PENDING', 'IN_PROGRESS', 'COMPLIED', 'NOT_COMPLIED'], true)) {
                $nextStatus = $cand;
            }
        }

        $upd = $this->pdo->prepare(
            'UPDATE application_instrument_rows
             SET status = ?, evidence_notes = ?, updated_by_officer_id = ?, row_version = row_version + 1
             WHERE application_id = ? AND section_id = ? AND row_version = ?'
        );
        $upd->execute([$nextStatus, $notes, $actorId, $appId, $sectionId, $expectedVersion]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Concurrent criterion edit — reload.', 409);
        }

        return ['status' => $nextStatus, 'evidence_notes' => $notes, 'row_version' => $expectedVersion + 1];
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateSection(int $sectionId, array $actorRoles, array $payload): array
    {
        if (!V4Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee or Program Chairs can edit criterion sections.', 403);
        }
        if ($sectionId <= 0) {
            throw new RuntimeException('Invalid section_id.', 422);
        }
        $title = substr(trim((string) ($payload['title'] ?? '')), 0, 255);
        $partType = strtoupper(trim((string) ($payload['part_type'] ?? '')));
        if ($title === '' || !in_array($partType, ['PART_I', 'PART_II'], true)) {
            throw new RuntimeException('Valid title and part_type (PART_I or PART_II) are required.', 422);
        }

        $upd = $this->pdo->prepare('UPDATE instrument_sections SET part_type = ?, title = ? WHERE section_id = ?');
        $upd->execute([$partType, $title, $sectionId]);

        $stmt = $this->pdo->prepare('SELECT section_id, part_type, section_code, title FROM instrument_sections WHERE section_id = ?');
        $stmt->execute([$sectionId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Criterion section not found.', 404);
        }
        return $row;
    }

    private function findApplicationId(string $programCode): int
    {
        $stmt = $this->pdo->prepare('SELECT application_id FROM applications WHERE program_code = ? ORDER BY application_id ASC LIMIT 1');
        $stmt->execute([$programCode]);
        return (int) ($stmt->fetchColumn() ?: 0);
    }
}
