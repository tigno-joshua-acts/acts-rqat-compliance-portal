<?php
declare(strict_types=1);

namespace App\Domain;

use App\Security\Rbac;
use PDO;
use RuntimeException;

/**
 * V4 Streamlined Tracker & Area Workbench Service.
 * Handles personalized RBAC, queued 2-step modal updates with row_version,
 * DOCUMENT (DOC-xxx) vs EXECUTION (TSK-xxx) invariants, reassignment requests,
 * comments/audit trail, and automatic criterion rollup.
 */
final class TrackerService
{
    public const VALID_STATUSES = ['Not Started', 'Drafting', 'For Review', 'Finalized'];
    public const VALID_COMMENT_TAGS = ['Progress Note', 'Review Insight', 'Blocker / Issue', 'Reassignment Request', 'System Audit'];
    public const SQL_POINTS_EXPR = "CASE v4_status WHEN 'Finalized' THEN 1.00 WHEN 'For Review' THEN 0.50 WHEN 'Drafting' THEN 0.25 ELSE 0.00 END";

    public static function statusPoints(string $status): float
    {
        return match ($status) {
            'Finalized' => 1.00,
            'For Review' => 0.50,
            'Drafting' => 0.25,
            default => 0.00,
        };
    }

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<string> $viewerRoles
     * @param array<string, mixed> $filters
     * @return array<string, mixed>
     */
    /**
     * @param list<string> $viewerRoles
     * @param array<string, mixed> $filters
     * @param array<string, mixed>|null $cycle
     * @return array<string, mixed>
     */
    public function listForTracker(int $viewerOfficerId, array $viewerRoles, array $filters = [], ?array $cycle = null): array
    {
        $isSteering = Rbac::isSteeringCommittee($viewerRoles);
        $requestedOfficer = isset($filters['officer_id']) && $filters['officer_id'] !== '' ? (string) $filters['officer_id'] : (string) $viewerOfficerId;

        if (!$isSteering && $requestedOfficer !== (string) $viewerOfficerId) {
            throw new RuntimeException('Regular PICs can only view their own assigned tracker.', 403);
        }

        $cycleSvc = new CycleService($this->pdo);
        $activeCycle = $cycle ?? $cycleSvc->getDefaultCycle();
        $cycleId = (int) $activeCycle['cycle_id'];
        $part1HostId = $cycleSvc->part1SourceCycleId($activeCycle);

        $where = ['d.archived_at IS NULL'];
        $params = [];

        if ($part1HostId === $cycleId) {
            $where[] = 'd.cycle_id = ?';
            $params[] = $cycleId;
        } else {
            $where[] = "((d.cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map mp2 INNER JOIN instrument_sections sp2 ON sp2.section_id = mp2.section_id WHERE mp2.deliverable_id = d.deliverable_id AND sp2.part_type = 'PART_II'))
                      OR (d.cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map mp1 INNER JOIN instrument_sections sp1 ON sp1.section_id = mp1.section_id WHERE mp1.deliverable_id = d.deliverable_id AND sp1.part_type = 'PART_I')))";
            $params[] = $cycleId;
            $params[] = $part1HostId;
        }

        if ($requestedOfficer !== 'ALL') {
            $oid = (int) $requestedOfficer;
            $where[] = '(d.lead_officer_id = ? OR d.co_owner_officer_id = ?)';
            $params[] = $oid;
            $params[] = $oid;
        }

        $status = trim((string) ($filters['status'] ?? ''));
        if ($status !== '' && in_array($status, self::VALID_STATUSES, true)) {
            $where[] = 'd.v4_status = ?';
            $params[] = $status;
        }

        $taskType = strtoupper(trim((string) ($filters['task_type'] ?? '')));
        if (in_array($taskType, ['DOCUMENT', 'EXECUTION'], true)) {
            $where[] = 'd.task_type = ?';
            $params[] = $taskType;
        }

        $program = strtoupper(trim((string) ($filters['program'] ?? '')));
        if ($program !== '' && $program !== 'ALL' && preg_match('/^[A-Z0-9_]{2,32}$/', $program)) {
            $where[] = "EXISTS (SELECT 1 FROM v4_deliverable_criteria_map m WHERE m.deliverable_id = d.deliverable_id AND m.program_code = ?)";
            $params[] = $program;
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $q);
            $like = '%' . $escaped . '%';
            $where[] = '(d.doc_code LIKE ? OR d.item_code LIKE ? OR d.deliverable_key LIKE ? OR d.required_artifact LIKE ? OR d.finding_summary LIKE ?)';
            array_push($params, $like, $like, $like, $like, $like);
        }

        $sql = 'SELECT d.*, o.full_name AS lead_name, co.full_name AS co_owner_name, rr.full_name AS requested_to_name, rrc.full_name AS requested_co_owner_name
                FROM v3_deliverables d
                INNER JOIN officers o ON o.officer_id = d.lead_officer_id
                LEFT JOIN officers co ON co.officer_id = d.co_owner_officer_id
                LEFT JOIN officers rr ON rr.officer_id = d.reassignment_requested_to_officer_id
                LEFT JOIN officers rrc ON rrc.officer_id = d.reassignment_requested_co_owner_officer_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY d.target_gate_date ASC, d.deliverable_id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        // Attach mapped Part -> Area -> Criteria metadata in Part -> Area -> Criteria -> Requirements sequence
        $mapRows = $this->pdo->query(
            "SELECT m.deliverable_id, m.program_code, s.section_id, s.part_type, s.section_order, s.section_code, s.title
             FROM v4_deliverable_criteria_map m
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             WHERE s.section_code NOT LIKE 'SB-%'
             ORDER BY s.part_type ASC, s.section_order ASC, s.section_id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
        $mapsByDeliv = [];
        foreach ($mapRows as $mr) {
            $mapsByDeliv[(int) $mr['deliverable_id']][] = $mr;
        }

        $parts = [
            'PART_I' => ['label' => 'Part I: General Requirements', 'areas' => []],
            'PART_II' => ['label' => 'Part II: Program Requirements', 'areas' => []],
        ];
        $flat = [];
        $finalized = 0;
        $earnedPoints = 0.0;
        $statusCounts = [
            'Not Started' => 0,
            'Drafting' => 0,
            'For Review' => 0,
            'Finalized' => 0,
        ];

        $delivIds = array_map(static fn (array $r): int => (int) $r['deliverable_id'], $rows);
        $findingsByDeliv = [];
        if ($delivIds !== []) {
            $placeholders = implode(',', array_fill(0, count($delivIds), '?'));
            $fStmt = $this->pdo->prepare(
                "SELECT deliverable_id, tag, body, resolved_at, created_at
                 FROM v4_deliverable_comments
                 WHERE deliverable_id IN ({$placeholders}) AND tag IN ('Review Insight', 'Blocker / Issue') AND archived_at IS NULL
                 ORDER BY comment_id DESC"
            );
            $fStmt->execute($delivIds);
            foreach ($fStmt->fetchAll(PDO::FETCH_ASSOC) as $fr) {
                $fid = (int) $fr['deliverable_id'];
                if (!isset($findingsByDeliv[$fid])) {
                    $findingsByDeliv[$fid] = [
                        'latest' => $fr,
                        'open_count' => 0,
                    ];
                }
                if (empty($fr['resolved_at'])) {
                    $findingsByDeliv[$fid]['open_count']++;
                }
            }
        }

        foreach ($rows as $r) {
            $did = (int) $r['deliverable_id'];
            $r['mappings'] = $mapsByDeliv[$did] ?? [];
            $r['mapped_section_ids'] = array_values(array_unique(array_map(static fn (array $m): int => (int) $m['section_id'], $r['mappings'])));
            $r['latest_finding'] = $findingsByDeliv[$did]['latest'] ?? null;
            $r['open_findings_count'] = $findingsByDeliv[$did]['open_count'] ?? 0;
            $flat[] = $r;
            $st = (string) ($r['v4_status'] ?? 'Not Started');
            $earnedPoints += self::statusPoints($st);
            if (isset($statusCounts[$st])) {
                $statusCounts[$st]++;
            }
            if ($st === 'Finalized') {
                $finalized++;
            }

            $primaryMap = null;
            if ($program !== '') {
                foreach ($r['mappings'] as $cand) {
                    if ((string) $cand['program_code'] === $program) {
                        $primaryMap = $cand;
                        break;
                    }
                }
            }
            if ($primaryMap === null) {
                $primaryMap = $r['mappings'][0] ?? [
                    'part_type' => 'PART_I',
                    'section_id' => 0,
                    'section_order' => 999,
                    'section_code' => 'UNMAPPED',
                    'title' => (string) ($r['eval_area'] ?: 'General Requirements'),
                    'program_code' => 'BSCS',
                ];
            }
            $pKey = (string) $primaryMap['part_type'];
            $sKey = (string) $primaryMap['section_code'];
            if (!isset($parts[$pKey]['areas'][$sKey])) {
                $parts[$pKey]['areas'][$sKey] = [
                    'section_id' => (int) $primaryMap['section_id'],
                    'section_order' => (int) ($primaryMap['section_order'] ?? 999),
                    'section_code' => $sKey,
                    'title' => (string) $primaryMap['title'],
                    'program_code' => (string) ($program !== '' ? $program : $primaryMap['program_code']),
                    'items' => [],
                    'finalized' => 0,
                ];
            }
            $parts[$pKey]['areas'][$sKey]['items'][] = $r;
            if ((string) $r['v4_status'] === 'Finalized') {
                $parts[$pKey]['areas'][$sKey]['finalized']++;
            }
        }

        // Enforce deterministic Part -> Area (section_order) -> Criteria -> Requirements (DOC before TSK, doc_code ASC)
        foreach ($parts as &$partGroup) {
            uasort($partGroup['areas'], static function (array $a, array $b): int {
                return ($a['section_order'] <=> $b['section_order']) ?: ($a['section_id'] <=> $b['section_id']);
            });
            foreach ($partGroup['areas'] as &$areaGroup) {
                usort($areaGroup['items'], static function (array $a, array $b): int {
                    $ta = ((string) ($a['task_type'] ?? 'DOCUMENT')) === 'EXECUTION' ? 1 : 0;
                    $tb = ((string) ($b['task_type'] ?? 'DOCUMENT')) === 'EXECUTION' ? 1 : 0;
                    if ($ta !== $tb) {
                        return $ta <=> $tb;
                    }
                    $ca = (string) ($a['doc_code'] ?: $a['item_code']);
                    $cb = (string) ($b['doc_code'] ?: $b['item_code']);
                    return strcmp($ca, $cb) ?: ((int) $a['deliverable_id'] <=> (int) $b['deliverable_id']);
                });
            }
            unset($areaGroup);
        }
        unset($partGroup);

        $total = count($flat);
        $pct = $total > 0 ? round(($earnedPoints / $total) * 100, 1) : 0.0;
        $officers = $this->listActiveOfficers();
        $targetOfficer = null;
        if ($requestedOfficer !== 'ALL') {
            $targetId = (int) $requestedOfficer;
            foreach ($officers as $off) {
                if ((int) $off['officer_id'] === $targetId) {
                    $targetOfficer = $off;
                    break;
                }
            }
        }

        return [
            'is_steering' => $isSteering,
            'active_officer_filter' => $requestedOfficer,
            'target_officer' => $targetOfficer,
            'total' => $total,
            'finalized' => $finalized,
            'earned_points' => round($earnedPoints, 2),
            'status_counts' => $statusCounts,
            'pct' => $pct,
            'parts' => $parts,
            'flat' => $flat,
            'priority_tasks' => $this->topPriorityTasks($viewerOfficerId, 3),
            'officers' => $officers,
        ];
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateDeliverable(int $deliverableId, int $actorId, array $actorRoles, array $payload): array
    {
        $row = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($row['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $row['cycle_id']);
        $isSteering = Rbac::isSteeringCommittee($actorRoles);
        $isOwner = (int) $row['lead_officer_id'] === $actorId || (int) ($row['co_owner_officer_id'] ?? 0) === $actorId;

        if (!$isSteering && !$isOwner) {
            throw new RuntimeException('You are not assigned to this item.', 403);
        }

        $expectedVersion = (int) ($payload['row_version'] ?? 0);
        if ($expectedVersion <= 0 || $expectedVersion !== (int) $row['row_version']) {
            throw new RuntimeException('Updated by another team member — reload row to get the latest version.', 409);
        }

        $nextStatus = array_key_exists('v4_status', $payload) ? trim((string) $payload['v4_status']) : (string) $row['v4_status'];
        if (!in_array($nextStatus, self::VALID_STATUSES, true)) {
            throw new RuntimeException('Invalid status value.', 422);
        }

        $nextTaskType = $isSteering && array_key_exists('task_type', $payload)
            ? strtoupper(trim((string) $payload['task_type']))
            : (string) $row['task_type'];
        if (!in_array($nextTaskType, ['DOCUMENT', 'EXECUTION'], true)) {
            throw new RuntimeException('Invalid task_type.', 422);
        }

        $forReviewUrl = array_key_exists('for_review_url', $payload)
            ? $this->validateHttpsOrEmpty((string) $payload['for_review_url'], 'Working Folder (For Review) URL')
            : (string) $row['for_review_url'];
        $finalizedUrl = array_key_exists('finalized_url', $payload)
            ? $this->validateHttpsOrEmpty((string) $payload['finalized_url'], 'Final PDF URL')
            : (string) $row['finalized_url'];

        // Resulting-state invariant: DOCUMENT + Finalized requires valid https:// Final PDF URL
        if ($nextTaskType === 'DOCUMENT' && $nextStatus === 'Finalized' && $finalizedUrl === '') {
            throw new RuntimeException('A valid https:// Final PDF URL is required before marking a Document as Finalized.', 422);
        }

        $nextLead = (int) $row['lead_officer_id'];
        if ($isSteering && array_key_exists('lead_officer_id', $payload) && (int) $payload['lead_officer_id'] > 0) {
            $nextLead = $this->assertActiveOfficer((int) $payload['lead_officer_id'], 'Lead PIC');
        }
        $nextCoOwner = array_key_exists('co_owner_officer_id', $payload)
            ? ((int) $payload['co_owner_officer_id'] > 0 ? $this->assertActiveOfficer((int) $payload['co_owner_officer_id'], 'Co-Owner') : null)
            : ($row['co_owner_officer_id'] !== null ? (int) $row['co_owner_officer_id'] : null);

        $nextDueDate = $isSteering && !empty($payload['target_gate_date'])
            ? $this->validateIsoDate((string) $payload['target_gate_date'], 'Target due date')
            : (string) $row['target_gate_date'];
        $completionNote = array_key_exists('completion_note', $payload)
            ? substr(trim((string) $payload['completion_note']), 0, 512)
            : (string) ($row['completion_note'] ?? '');

        $legacyStage = match ($nextStatus) {
            'Finalized' => 'COMMITTEE_VERIFIED',
            'For Review' => 'SIGNED',
            default => 'DRAFT',
        };

        $upd = $this->pdo->prepare(
            'UPDATE v3_deliverables
             SET task_type = ?, v4_status = ?, stage = ?, lead_officer_id = ?, co_owner_officer_id = ?,
                 target_gate_date = ?, for_review_url = ?, finalized_url = ?, completion_note = ?,
                 row_version = row_version + 1
             WHERE deliverable_id = ? AND row_version = ?'
        );
        $upd->execute([
            $nextTaskType,
            $nextStatus,
            $legacyStage,
            $nextLead,
            $nextCoOwner,
            $nextDueDate,
            $forReviewUrl,
            $finalizedUrl,
            $completionNote,
            $deliverableId,
            $expectedVersion,
        ]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Concurrent update detected — reload row.', 409);
        }

        // Automatic System Audit logs
        $actorName = $this->officerName($actorId);
        if ($nextStatus !== (string) $row['v4_status']) {
            $this->insertComment($deliverableId, $actorId, 'System Audit', sprintf('Status changed from %s to %s by %s', $row['v4_status'], $nextStatus, $actorName));
        }
        if ($nextLead !== (int) $row['lead_officer_id']) {
            $this->insertComment($deliverableId, $actorId, 'System Audit', sprintf('Reassigned from %s to %s by %s', $this->officerName((int) $row['lead_officer_id']), $this->officerName($nextLead), $actorName));
        }

        $rollup = $this->recalculateMappedCriteriaForDeliverable($deliverableId);
        return [
            'deliverable' => $this->fetchDeliverable($deliverableId),
            'rollup' => $rollup,
        ];
    }

    /**
     * Enforces explicit state-machine transitions (no manual status jumping) + anti-self-review on Finalized.
     *
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function transitionDeliverable(int $deliverableId, int $actorId, array $actorRoles, array $payload): array
    {
        $row = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($row['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $row['cycle_id']);
        $isSteering = Rbac::isSteeringCommittee($actorRoles);
        $isOwner = (int) $row['lead_officer_id'] === $actorId || (int) ($row['co_owner_officer_id'] ?? 0) === $actorId;

        if (!$isSteering && !$isOwner) {
            throw new RuntimeException('You are not assigned to this item.', 403);
        }

        $current = (string) $row['v4_status'];
        $target = trim((string) ($payload['target_status'] ?? ''));
        $allowedMap = [
            'Not Started' => ['Drafting'],
            'Drafting' => ['For Review', 'Not Started'],
            'For Review' => ['Finalized', 'Drafting'],
            'Finalized' => ['For Review'],
        ];
        if (!in_array($target, $allowedMap[$current] ?? [], true)) {
            throw new RuntimeException(sprintf('Invalid status transition from %s to %s.', $current, $target ?: '(empty)'), 422);
        }

        if (($current === 'For Review' && $target === 'Finalized') || ($current === 'Finalized' && $target === 'For Review')) {
            if (!$isSteering) {
                throw new RuntimeException('Only Steering Committee members can approve/finalize or reopen deliverables.', 403);
            }
            if ($target === 'Finalized' && (int) $row['lead_officer_id'] === $actorId) {
                throw new RuntimeException('Anti-self-review: Lead PIC cannot finalize their own deliverable. Route to another Steering Committee reviewer.', 403);
            }
        }

        $taskType = (string) ($row['task_type'] ?? 'DOCUMENT');
        $forReviewUrl = array_key_exists('for_review_url', $payload)
            ? trim((string) $payload['for_review_url'])
            : trim((string) ($row['for_review_url'] ?? ''));
        $finalizedUrl = array_key_exists('finalized_url', $payload)
            ? trim((string) $payload['finalized_url'])
            : trim((string) ($row['finalized_url'] ?? ''));

        if ($taskType === 'DOCUMENT' && $target === 'For Review' && $forReviewUrl === '') {
            throw new RuntimeException('A valid https:// Working Folder (For Review) URL is required before submitting a Document for review.', 422);
        }
        if ($taskType === 'DOCUMENT' && $target === 'Finalized' && $finalizedUrl === '') {
            throw new RuntimeException('A valid https:// Final PDF URL is required before finalizing a Document.', 422);
        }

        $updatePayload = [
            'row_version' => (int) ($payload['row_version'] ?? 0),
            'v4_status' => $target,
        ];
        if (array_key_exists('for_review_url', $payload)) {
            $updatePayload['for_review_url'] = $forReviewUrl;
        }
        if (array_key_exists('finalized_url', $payload)) {
            $updatePayload['finalized_url'] = $finalizedUrl;
        }
        if (array_key_exists('completion_note', $payload)) {
            $updatePayload['completion_note'] = (string) $payload['completion_note'];
        }

        $res = $this->updateDeliverable($deliverableId, $actorId, $actorRoles, $updatePayload);

        $note = trim((string) ($payload['transition_note'] ?? ''));
        if ($note !== '') {
            $tag = ($current === 'For Review' && $target === 'Drafting' && $isSteering) ? 'Review Insight' : 'Progress Note';
            $this->insertComment($deliverableId, $actorId, $tag, sprintf('[%s -> %s] %s', $current, $target, $note));
        }

        return $res;
    }

    /**
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function requestReassignment(int $deliverableId, int $actorId, array $actorRoles, int $proposedOfficerId, string $reason, int $expectedVersion, ?int $proposedCoOwnerId = null): array
    {
        $row = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($row['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $row['cycle_id']);
        $isSteering = Rbac::isSteeringCommittee($actorRoles);
        $isOwner = (int) $row['lead_officer_id'] === $actorId || (int) ($row['co_owner_officer_id'] ?? 0) === $actorId;
        if (!$isSteering && !$isOwner) {
            throw new RuntimeException('Only the assigned PIC or Steering Committee can request reassignment.', 403);
        }
        if ($expectedVersion <= 0 || $expectedVersion !== (int) $row['row_version']) {
            throw new RuntimeException('Updated by another team member — reload row.', 409);
        }
        $cleanReason = trim($reason);
        if ($proposedOfficerId <= 0 || $cleanReason === '') {
            throw new RuntimeException('Proposed Lead PIC and reason are required.', 422);
        }
        $this->assertActiveOfficer($proposedOfficerId, 'Proposed Lead PIC');
        $cleanCoId = ($proposedCoOwnerId !== null && $proposedCoOwnerId > 0) ? $proposedCoOwnerId : null;
        if ($cleanCoId !== null) {
            if ($cleanCoId === $proposedOfficerId) {
                throw new RuntimeException('Proposed Lead PIC and Co-PIC must be different officers.', 422);
            }
            $this->assertActiveOfficer($cleanCoId, 'Proposed Co-PIC');
        }

        $upd = $this->pdo->prepare(
            'UPDATE v3_deliverables
             SET reassignment_requested_to_officer_id = ?, reassignment_requested_co_owner_officer_id = ?, reassignment_reason = ?, row_version = row_version + 1
             WHERE deliverable_id = ? AND row_version = ?'
        );
        $upd->execute([$proposedOfficerId, $cleanCoId, substr($cleanReason, 0, 512), $deliverableId, $expectedVersion]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Concurrent update detected — reload row.', 409);
        }

        $coLabel = $cleanCoId !== null ? $this->officerName($cleanCoId) : 'None';
        $this->insertComment(
            $deliverableId,
            $actorId,
            'Reassignment Request',
            sprintf('%s requested reassignment — Lead PIC: %s, Co-PIC: %s (%s)', $this->officerName($actorId), $this->officerName($proposedOfficerId), $coLabel, $cleanReason)
        );
        return $this->fetchDeliverable($deliverableId);
    }

    /**
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function resolveReassignment(int $deliverableId, int $actorId, array $actorRoles, string $decision): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can approve or decline reassignment requests.', 403);
        }
        $row = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($row['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $row['cycle_id']);
        $targetOid = (int) ($row['reassignment_requested_to_officer_id'] ?? 0);
        if ($targetOid <= 0) {
            throw new RuntimeException('No pending reassignment request on this item.', 422);
        }
        $targetCoOid = !empty($row['reassignment_requested_co_owner_officer_id'])
            ? (int) $row['reassignment_requested_co_owner_officer_id']
            : null;

        $actorName = $this->officerName($actorId);
        if ($decision === 'approve') {
            $oldLead = (int) $row['lead_officer_id'];
            $this->pdo->prepare(
                "UPDATE v3_deliverables
                 SET lead_officer_id = ?, co_owner_officer_id = ?, reassignment_requested_to_officer_id = NULL, reassignment_requested_co_owner_officer_id = NULL, reassignment_reason = '', row_version = row_version + 1
                 WHERE deliverable_id = ?"
            )->execute([$targetOid, $targetCoOid, $deliverableId]);
            $coLabel = $targetCoOid !== null ? $this->officerName($targetCoOid) : 'None';
            $this->insertComment(
                $deliverableId,
                $actorId,
                'System Audit',
                sprintf('Reassignment approved by %s (Lead: %s -> %s; Co-PIC: %s)', $actorName, $this->officerName($oldLead), $this->officerName($targetOid), $coLabel)
            );
            $this->logAudit($actorId, 'REASSIGNMENT_APPROVED', ['deliverable_id' => $deliverableId, 'old_lead_id' => $oldLead, 'new_lead_id' => $targetOid]);
        } else {
            $this->pdo->prepare(
                "UPDATE v3_deliverables
                 SET reassignment_requested_to_officer_id = NULL, reassignment_requested_co_owner_officer_id = NULL, reassignment_reason = '', row_version = row_version + 1
                 WHERE deliverable_id = ?"
            )->execute([$deliverableId]);
            $this->insertComment(
                $deliverableId,
                $actorId,
                'System Audit',
                sprintf('Reassignment request to %s declined by %s', $this->officerName($targetOid), $actorName)
            );
        }
        return $this->fetchDeliverable($deliverableId);
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function createDeliverable(int $actorId, array $actorRoles, array $payload, ?array $cycle = null): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can add new requirements or tasks.', 403);
        }
        $taskType = strtoupper(trim((string) ($payload['task_type'] ?? 'DOCUMENT')));
        if (!in_array($taskType, ['DOCUMENT', 'EXECUTION'], true)) {
            throw new RuntimeException('Invalid task_type.', 422);
        }
        $title = trim((string) ($payload['title'] ?? ''));
        $leadId = (int) ($payload['lead_officer_id'] ?? 0);
        if ($title === '' || $leadId <= 0) {
            throw new RuntimeException('Title and Lead PIC are required.', 422);
        }
        $progScope = strtoupper(trim((string) ($payload['program_scope'] ?? 'INSTITUTIONAL')));
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, $progScope);
        $this->assertActiveOfficer($leadId, 'Lead PIC');

        $cycleSvc = new CycleService($this->pdo);
        $activeCycle = $cycle ?? (!empty($payload['cycle_id']) ? $cycleSvc->getCycle((int) $payload['cycle_id']) : null) ?? $cycleSvc->getDefaultCycle();
        $cycleId = (int) $activeCycle['cycle_id'];
        $sectionId = (int) ($payload['section_id'] ?? 0);
        $targetCycleId = $cycleId;
        if ($sectionId > 0) {
            $ptStmt = $this->pdo->prepare('SELECT part_type FROM instrument_sections WHERE section_id = ?');
            $ptStmt->execute([$sectionId]);
            if ((string) $ptStmt->fetchColumn() === 'PART_I') {
                $targetCycleId = $cycleSvc->part1SourceCycleId($activeCycle);
            }
        }
        $cycleSvc->requireWritableCycle($targetCycleId);

        $prefix = $taskType === 'EXECUTION' ? 'TSK' : 'DOC';
        $nextNum = ((int) $this->pdo->query('SELECT COALESCE(MAX(deliverable_id), 0) FROM v3_deliverables')->fetchColumn()) + 1;
        $code = trim((string) ($payload['code'] ?? ''));
        if ($code === '') {
            $code = sprintf('%s-%03d', $prefix, $nextNum);
        }
        $delivKey = trim((string) ($payload['deliverable_key'] ?? ''));
        if ($delivKey === '') {
            $delivKey = 'V4-' . $code . '-' . $nextNum;
        }
        $dupStmt = $this->pdo->prepare('SELECT deliverable_id, archived_at FROM v3_deliverables WHERE cycle_id = ? AND deliverable_key = ?');
        $dupStmt->execute([$targetCycleId, $delivKey]);
        $dupRow = $dupStmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($dupRow)) {
            $hint = !empty($dupRow['archived_at']) ? ' (archived — restore instead)' : '';
            throw new RuntimeException('Deliverable key "' . $delivKey . '" already exists in this cycle' . $hint . '.', 409);
        }

        $defaultGate = !empty($activeCycle['internal_gate_date']) ? (string) $activeCycle['internal_gate_date'] : '2027-01-09';
        $dueDate = $this->validateIsoDate((string) ($payload['target_gate_date'] ?? $defaultGate), 'Target due date');
        $allowedPrograms = (new EvaluationService($this->pdo))->listProgramsForCycle($activeCycle);
        $programScope = strtoupper(trim((string) ($payload['program_code'] ?? ($allowedPrograms[0] ?? 'BSCS'))));
        if ($programScope !== 'INSTITUTIONAL' && $programScope !== 'ALL' && !in_array($programScope, $allowedPrograms, true)) {
            $programScope = $allowedPrograms[0] ?? 'BSCS';
        }

        $evalArea = trim((string) ($payload['eval_area'] ?? ''));
        if ($evalArea === '' && $sectionId > 0) {
            $evalArea = $this->deriveEvalAreaFromSectionId($sectionId);
        }
        if ($evalArea === '') {
            $evalArea = 'General Requirements';
        }
        $reqDesc = trim((string) ($payload['requirement_description'] ?? ''));

        $ins = $this->pdo->prepare(
            "INSERT INTO v3_deliverables
                (cycle_id, deliverable_key, ltr_code, item_code, eval_area, finding_summary, required_artifact, requirement_description, doc_code, eval_citation,
                 program_scope, lead_officer_id, target_gate_date, stage, task_type, v4_status, row_version)
             VALUES (?, ?, 'ACTS-2026-V4', ?, ?, ?, ?, ?, ?, 'CHED V4 Added', ?, ?, ?, 'DRAFT', ?, 'Not Started', 1)"
        );
        $ins->execute([
            $targetCycleId,
            $delivKey,
            substr($code, 0, 16),
            substr($evalArea, 0, 255),
            $title,
            $title,
            $reqDesc !== '' ? $reqDesc : null,
            substr($code, 0, 64),
            $programScope,
            $leadId,
            $dueDate,
            $taskType,
        ]);
        $newId = (int) $this->pdo->lastInsertId();

        if ($sectionId > 0) {
            $progs = ($programScope === 'INSTITUTIONAL' || $programScope === 'ALL') ? $allowedPrograms : [$programScope];
            $mapIns = $this->pdo->prepare('INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, ?, ?)');
            foreach ($progs as $p) {
                $mapIns->execute([$newId, $p, $sectionId]);
            }
            $this->recalculateMappedCriteriaForDeliverable($newId);
        }

        $this->insertComment($newId, $actorId, 'System Audit', sprintf('Created %s (%s) by %s', $code, $taskType, $this->officerName($actorId)));
        return $this->fetchDeliverable($newId);
    }

    /**
     * @param list<string>|null $actorRoles
     * @return array<string, mixed>
     */
    public function addComment(int $deliverableId, int $actorId, string $tag, string $body, ?array $actorRoles = null): array
    {
        $row = $this->fetchDeliverable($deliverableId);
        (new CycleService($this->pdo))->requireWritableCycle((int) $row['cycle_id']);
        if (!in_array($tag, ['Progress Note', 'Review Insight', 'Blocker / Issue'], true)) {
            $tag = 'Progress Note';
        }
        if ($actorRoles !== null && in_array($tag, ['Review Insight', 'Blocker / Issue'], true) && !Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can post official findings or blockers.', 403);
        }
        $clean = trim($body);
        if ($clean === '') {
            throw new RuntimeException('Comment body cannot be empty.', 422);
        }
        $id = $this->insertComment($deliverableId, $actorId, $tag, $clean);
        return $this->fetchComment($id);
    }

    /**
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function resolveComment(int $commentId, int $actorId, array $actorRoles, string $action = 'resolve', string $resolutionNote = ''): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can resolve or reopen findings.', 403);
        }
        $row = $this->fetchComment($commentId);
        if (!in_array((string) $row['tag'], ['Review Insight', 'Blocker / Issue'], true)) {
            throw new RuntimeException('Only Review Insight or Blocker / Issue entries can be resolved.', 422);
        }

        $did = (int) $row['deliverable_id'];
        $dRow = $this->fetchDeliverable($did);
        (new CycleService($this->pdo))->requireWritableCycle((int) $dRow['cycle_id']);
        $actorName = $this->officerName($actorId);
        if ($action === 'reopen') {
            $this->pdo->prepare('UPDATE v4_deliverable_comments SET resolved_at = NULL, resolved_by_officer_id = NULL, resolution_note = NULL WHERE comment_id = ?')
                ->execute([$commentId]);
            $this->insertComment($did, $actorId, 'System Audit', sprintf('Reopened finding #%d (%s) by %s', $commentId, (string) $row['tag'], $actorName));
        } else {
            $note = trim($resolutionNote);
            $noteVal = $note !== '' ? mb_substr($note, 0, 500) : null;
            $this->pdo->prepare('UPDATE v4_deliverable_comments SET resolved_at = NOW(), resolved_by_officer_id = ?, resolution_note = ? WHERE comment_id = ?')
                ->execute([$actorId, $noteVal, $commentId]);
            $this->insertComment(
                $did,
                $actorId,
                'System Audit',
                sprintf('Resolved finding #%d (%s) by %s%s', $commentId, (string) $row['tag'], $actorName, $noteVal !== null ? ': ' . $noteVal : '')
            );
        }

        return $this->fetchComment($commentId);
    }

    /**
     * Archive or restore a Steering Committee finding (Review Insight / Blocker / Issue).
     *
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function archiveComment(int $commentId, int $actorId, array $actorRoles, string $action = 'archive'): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can archive or restore findings.', 403);
        }
        $row = $this->fetchComment($commentId);
        if (!in_array((string) $row['tag'], ['Review Insight', 'Blocker / Issue'], true)) {
            throw new RuntimeException('Only Review Insight or Blocker / Issue entries can be archived.', 422);
        }
        $did = (int) $row['deliverable_id'];
        $dRow = $this->fetchDeliverable($did);
        (new CycleService($this->pdo))->requireWritableCycle((int) $dRow['cycle_id']);
        $actorName = $this->officerName($actorId);
        if ($action === 'restore') {
            $this->pdo->prepare('UPDATE v4_deliverable_comments SET archived_at = NULL, archived_by_officer_id = NULL WHERE comment_id = ?')
                ->execute([$commentId]);
            $this->insertComment($did, $actorId, 'System Audit', sprintf('Restored finding #%d (%s) by %s', $commentId, (string) $row['tag'], $actorName));
        } else {
            $this->pdo->prepare('UPDATE v4_deliverable_comments SET archived_at = NOW(), archived_by_officer_id = ? WHERE comment_id = ?')
                ->execute([$actorId, $commentId]);
            $this->insertComment($did, $actorId, 'System Audit', sprintf('Archived finding #%d (%s) by %s', $commentId, (string) $row['tag'], $actorName));
        }
        return $this->fetchComment($commentId);
    }

    /**
     * Permanently delete a Steering Committee finding (Review Insight / Blocker / Issue).
     *
     * @param list<string> $actorRoles
     * @return array<string, mixed>
     */
    public function deleteComment(int $commentId, int $actorId, array $actorRoles): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee members can delete findings.', 403);
        }
        $row = $this->fetchComment($commentId);
        if (!in_array((string) $row['tag'], ['Review Insight', 'Blocker / Issue'], true)) {
            throw new RuntimeException('Only Review Insight or Blocker / Issue entries can be deleted.', 422);
        }
        $did = (int) $row['deliverable_id'];
        $dRow = $this->fetchDeliverable($did);
        (new CycleService($this->pdo))->requireWritableCycle((int) $dRow['cycle_id']);
        $actorName = $this->officerName($actorId);
        $this->pdo->prepare('DELETE FROM v4_deliverable_comments WHERE comment_id = ?')->execute([$commentId]);
        $this->insertComment($did, $actorId, 'System Audit', sprintf('Deleted finding #%d (%s) by %s', $commentId, (string) $row['tag'], $actorName));
        return ['deleted' => true, 'comment_id' => $commentId];
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchComment(int $commentId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.*, o.full_name AS author_name, ro.full_name AS resolved_by_name
             FROM v4_deliverable_comments c
             LEFT JOIN officers o ON o.officer_id = c.officer_id
             LEFT JOIN officers ro ON ro.officer_id = c.resolved_by_officer_id
             WHERE c.comment_id = ?'
        );
        $stmt->execute([$commentId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) {
            throw new RuntimeException('Comment or finding not found.', 404);
        }
        return $row;
    }

    /**
     * @param array<string, mixed>|null $cycle
     * @return list<array<string, mixed>>
     */
    public function topPriorityTasks(int $officerId, int $limit = 3, ?array $cycle = null): array
    {
        $cycleSvc = new CycleService($this->pdo);
        $activeCycle = $cycle ?? $cycleSvc->getDefaultCycle();
        $cycleId = (int) $activeCycle['cycle_id'];
        $part1HostId = $cycleSvc->part1SourceCycleId($activeCycle);

        $cycleWhere = $part1HostId === $cycleId
            ? 'cycle_id = ?'
            : "((cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map mp2 INNER JOIN instrument_sections sp2 ON sp2.section_id = mp2.section_id WHERE mp2.deliverable_id = v3_deliverables.deliverable_id AND sp2.part_type = 'PART_II'))
                OR (cycle_id = ? AND EXISTS (SELECT 1 FROM v4_deliverable_criteria_map mp1 INNER JOIN instrument_sections sp1 ON sp1.section_id = mp1.section_id WHERE mp1.deliverable_id = v3_deliverables.deliverable_id AND sp1.part_type = 'PART_I')))";
        $params = $part1HostId === $cycleId
            ? [$officerId, $officerId, $cycleId]
            : [$officerId, $officerId, $cycleId, $part1HostId];

        $stmt = $this->pdo->prepare(
            "SELECT deliverable_id, row_version, lead_officer_id, doc_code, item_code, task_type, v4_status, required_artifact, target_gate_date, for_review_url, finalized_url, completion_note
             FROM v3_deliverables
             WHERE (lead_officer_id = ? OR co_owner_officer_id = ?) AND archived_at IS NULL AND v4_status <> 'Finalized' AND {$cycleWhere}
             ORDER BY target_gate_date ASC, FIELD(v4_status, 'For Review', 'Drafting', 'Not Started'), deliverable_id ASC
             LIMIT " . max(1, $limit)
        );
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function archiveDeliverable(int $deliverableId, int $actorId, array $actorRoles, array $payload): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee or Program Chairs can archive requirements.', 403);
        }
        $cur = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($cur['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $cur['cycle_id']);
        $expectedVersion = (int) ($payload['row_version'] ?? 0);
        if ($expectedVersion <= 0 || (int) $cur['row_version'] !== $expectedVersion) {
            throw new RuntimeException('Row was modified by another user. Reload and try again.', 409);
        }
        $reason = substr(trim((string) ($payload['archive_reason'] ?? '')), 0, 255);

        $upd = $this->pdo->prepare(
            'UPDATE v3_deliverables
             SET archived_at = NOW(), archived_by_officer_id = ?, archive_reason = ?, row_version = row_version + 1
             WHERE deliverable_id = ? AND row_version = ?'
        );
        $upd->execute([$actorId, $reason, $deliverableId, $expectedVersion]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Concurrent update conflict. Reload and retry.', 409);
        }

        $note = $reason !== '' ? "Archived requirement: {$reason}" : 'Archived requirement as unnecessary.';
        $this->insertComment($deliverableId, $actorId, 'System Audit', $note);
        $this->logAudit($actorId, 'DELIVERABLE_ARCHIVED', ['deliverable_id' => $deliverableId, 'reason' => $reason]);
        $this->recalculateMappedCriteriaForDeliverable($deliverableId);

        return $this->fetchDeliverable($deliverableId);
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function restoreDeliverable(int $deliverableId, int $actorId, array $actorRoles, array $payload): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee or Program Chairs can restore requirements.', 403);
        }
        $cur = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($cur['program_scope'] ?? ''));
        (new CycleService($this->pdo))->requireWritableCycle((int) $cur['cycle_id']);
        $expectedVersion = (int) ($payload['row_version'] ?? 0);
        if ($expectedVersion <= 0 || (int) $cur['row_version'] !== $expectedVersion) {
            throw new RuntimeException('Row was modified by another user. Reload and try again.', 409);
        }

        $upd = $this->pdo->prepare(
            "UPDATE v3_deliverables
             SET archived_at = NULL, archived_by_officer_id = NULL, archive_reason = '', row_version = row_version + 1
             WHERE deliverable_id = ? AND row_version = ?"
        );
        $upd->execute([$deliverableId, $expectedVersion]);
        if ($upd->rowCount() === 0) {
            throw new RuntimeException('Concurrent update conflict. Reload and retry.', 409);
        }

        $this->insertComment($deliverableId, $actorId, 'System Audit', 'Restored archived requirement.');
        $this->logAudit($actorId, 'DELIVERABLE_RESTORED', ['deliverable_id' => $deliverableId]);
        $this->recalculateMappedCriteriaForDeliverable($deliverableId);

        return $this->fetchDeliverable($deliverableId);
    }

    /**
     * @param list<string> $actorRoles
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function editDeliverableStructure(int $deliverableId, int $actorId, array $actorRoles, array $payload): array
    {
        if (!Rbac::isSteeringCommittee($actorRoles)) {
            throw new RuntimeException('Only Steering Committee or Program Chairs can edit requirement structure.', 403);
        }
        $cur = $this->fetchDeliverable($deliverableId);
        Rbac::requireProgramChairScope($this->pdo, $actorId, $actorRoles, (string) ($cur['program_scope'] ?? ''));
        $cycleSvc = new CycleService($this->pdo);
        $delivCycle = $cycleSvc->requireWritableCycle((int) $cur['cycle_id']);
        $expectedVersion = (int) ($payload['row_version'] ?? 0);
        if ($expectedVersion <= 0 || (int) $cur['row_version'] !== $expectedVersion) {
            throw new RuntimeException('Row was modified by another user. Reload and try again.', 409);
        }

        $allowedProgs = (new EvaluationService($this->pdo))->listProgramsForCycle($delivCycle);
        $programScope = strtoupper(trim((string) ($payload['program_scope'] ?? $cur['program_scope'])));
        if (!in_array($programScope, array_merge($allowedProgs, ['ALL', 'INSTITUTIONAL']), true)) {
            throw new RuntimeException('Invalid program_scope for this cycle.', 422);
        }
        $taskType = strtoupper(trim((string) ($payload['task_type'] ?? $cur['task_type'])));
        if (!in_array($taskType, ['DOCUMENT', 'EXECUTION'], true)) {
            throw new RuntimeException('Task type must be DOCUMENT or EXECUTION.', 422);
        }

        $requiredArtifact = trim((string) ($payload['required_artifact'] ?? $cur['required_artifact']));
        if ($requiredArtifact === '') {
            throw new RuntimeException('Required artifact / title cannot be empty.', 422);
        }
        $secIds = [];
        $hasMappingPayload = array_key_exists('section_ids', $payload) || array_key_exists('section_id', $payload);
        if (array_key_exists('section_ids', $payload) && is_array($payload['section_ids'])) {
            $secIds = array_map('intval', $payload['section_ids']);
        }
        $primarySecId = (int) ($payload['section_id'] ?? 0);
        if ($primarySecId > 0) {
            array_unshift($secIds, $primarySecId);
        }
        $secIds = array_values(array_unique(array_filter($secIds, static fn(int $id): bool => $id > 0)));
        $evalArea = substr(trim((string) ($payload['eval_area'] ?? $cur['eval_area'])), 0, 255);
        if ($evalArea === '' && $secIds !== []) {
            $evalArea = substr($this->deriveEvalAreaFromSectionId($secIds[0]), 0, 255);
        }
        $reqDesc = array_key_exists('requirement_description', $payload)
            ? trim((string) $payload['requirement_description'])
            : trim((string) ($cur['requirement_description'] ?? ''));
        $findingSummary = trim((string) ($payload['finding_summary'] ?? $cur['finding_summary']));
        $docCode = substr(trim((string) ($payload['doc_code'] ?? $cur['doc_code'])), 0, 64);
        $targetDate = $this->validateIsoDate((string) ($payload['target_gate_date'] ?? $cur['target_gate_date']), 'Target gate date');
        $leadId = $this->assertActiveOfficer((int) ($payload['lead_officer_id'] ?? $cur['lead_officer_id']), 'Lead PIC');
        $coOwnerId = array_key_exists('co_owner_officer_id', $payload)
            ? ((int) $payload['co_owner_officer_id'] > 0 ? (int) $payload['co_owner_officer_id'] : null)
            : ($cur['co_owner_officer_id'] !== null ? (int) $cur['co_owner_officer_id'] : null);
        if ($coOwnerId !== null) {
            if ($coOwnerId === $leadId) {
                throw new RuntimeException('Lead PIC and Co-PIC must be different officers.', 422);
            }
            $this->assertActiveOfficer($coOwnerId, 'Co-PIC');
        }

        $oldPairsStmt = $this->pdo->prepare('SELECT program_code, section_id FROM v4_deliverable_criteria_map WHERE deliverable_id = ?');
        $oldPairsStmt->execute([$deliverableId]);
        $oldPairs = $oldPairsStmt->fetchAll(PDO::FETCH_ASSOC);

        $this->pdo->beginTransaction();
        try {
            $upd = $this->pdo->prepare(
                'UPDATE v3_deliverables
                 SET eval_area = ?, program_scope = ?, task_type = ?, doc_code = ?,
                     required_artifact = ?, requirement_description = ?, finding_summary = ?, target_gate_date = ?,
                     lead_officer_id = ?, co_owner_officer_id = ?, row_version = row_version + 1
                 WHERE deliverable_id = ? AND row_version = ?'
            );
            $upd->execute([
                $evalArea,
                $programScope,
                $taskType,
                $docCode,
                $requiredArtifact,
                $reqDesc !== '' ? $reqDesc : null,
                $findingSummary,
                $targetDate,
                $leadId,
                $coOwnerId,
                $deliverableId,
                $expectedVersion,
            ]);
            if ($upd->rowCount() === 0) {
                throw new RuntimeException('Concurrent update conflict. Reload and retry.', 409);
            }

            $allPairs = $oldPairs;
            if ($hasMappingPayload) {
                $this->pdo->prepare('DELETE FROM v4_deliverable_criteria_map WHERE deliverable_id = ?')->execute([$deliverableId]);
                $mapProgs = ($programScope === 'ALL' || $programScope === 'INSTITUTIONAL') ? $allowedProgs : [$programScope];
                $insMap = $this->pdo->prepare('INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, ?, ?)');
                foreach ($mapProgs as $mp) {
                    foreach ($secIds as $sid) {
                        $insMap->execute([$deliverableId, $mp, $sid]);
                        $allPairs[] = ['program_code' => $mp, 'section_id' => $sid];
                    }
                }
            }

            $this->insertComment($deliverableId, $actorId, 'System Audit', 'Updated requirement structure / Part-Area-Criteria mapping.');
            $this->pdo->commit();
        } catch (\Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        $this->recalculateCriteriaPairs($allPairs);
        return $this->fetchDeliverable($deliverableId);
    }

    /**
     * Toggle whether a deliverable is physically filed in a specific program's binder.
     *
     * @return array<string, mixed>
     */
    public function setBinderCheck(int $deliverableId, string $programCode, bool $inBinder, int $actorId, ?int $activeCycleId = null): array
    {
        $prog = strtoupper(trim($programCode));
        if ($prog === 'ALL' || !preg_match('/^[A-Z0-9_]{2,32}$/', $prog)) {
            throw new RuntimeException('Program code must be a specific program (not ALL).', 422);
        }
        $deliv = $this->fetchDeliverable($deliverableId);
        $targetCycleId = ($activeCycleId !== null && $activeCycleId > 0) ? $activeCycleId : (int) $deliv['cycle_id'];
        (new CycleService($this->pdo))->requireWritableCycle($targetCycleId);
        $this->assertActiveOfficer($actorId, 'Officer');

        $stmt = $this->pdo->prepare(
            'INSERT INTO v4_binder_checks (cycle_id, deliverable_id, program_code, in_binder, checked_by_officer_id, checked_at)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                in_binder = VALUES(in_binder),
                checked_by_officer_id = VALUES(checked_by_officer_id),
                checked_at = VALUES(checked_at)'
        );
        $stmt->execute([
            $targetCycleId,
            $deliverableId,
            $prog,
            $inBinder ? 1 : 0,
            $actorId,
            $inBinder ? date('Y-m-d H:i:s') : null,
        ]);

        return [
            'cycle_id' => $targetCycleId,
            'deliverable_id' => $deliverableId,
            'program_code' => $prog,
            'in_binder' => $inBinder,
        ];
    }

    private function deriveEvalAreaFromSectionId(int $sectionId): string
    {
        $secStmt = $this->pdo->prepare('SELECT part_type, section_code FROM instrument_sections WHERE section_id = ? LIMIT 1');
        $secStmt->execute([$sectionId]);
        $secRow = $secStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($secRow)) {
            return '';
        }
        $partLbl = ((string) $secRow['part_type'] === 'PART_I') ? 'Part I' : 'Part II';
        return $partLbl . ' — ' . EvaluationService::officialAreaLabel((string) $secRow['section_code']) . ' (' . (string) $secRow['section_code'] . ')';
    }

    /**
     * @return array<string, mixed>
     */
    public function recalculateMappedCriteriaForDeliverable(int $deliverableId): array
    {
        $dStmt = $this->pdo->prepare('SELECT cycle_id FROM v3_deliverables WHERE deliverable_id = ?');
        $dStmt->execute([$deliverableId]);
        $cycleId = (int) ($dStmt->fetchColumn() ?: 0);

        $pairs = $this->pdo->prepare('SELECT program_code, section_id FROM v4_deliverable_criteria_map WHERE deliverable_id = ?');
        $pairs->execute([$deliverableId]);
        return $this->recalculateCriteriaPairs($pairs->fetchAll(PDO::FETCH_ASSOC), $cycleId);
    }

    /**
     * @param list<array<string, mixed>> $pairs
     * @return array<string, mixed>
     */
    private function recalculateCriteriaPairs(array $pairs, int $cycleId = 0): array
    {
        if ($cycleId <= 0) {
            $cycleId = (int) ((new CycleService($this->pdo))->getDefaultCycle()['cycle_id']);
        }
        $delivStmt = $this->pdo->prepare(
            'SELECT d.v4_status FROM v4_deliverable_criteria_map m INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id WHERE m.program_code = ? AND m.section_id = ? AND d.cycle_id = ? AND d.archived_at IS NULL'
        );
        $updRow = $this->pdo->prepare(
            "INSERT INTO v5_cycle_section_states (cycle_id, program_code, section_id, status, is_auto_calculated, row_version)
             VALUES (?, ?, ?, ?, 1, 1)
             ON DUPLICATE KEY UPDATE status = VALUES(status), is_auto_calculated = 1, row_version = row_version + 1"
        );

        $seen = [];
        foreach ($pairs as $pair) {
            $prog = (string) $pair['program_code'];
            $secId = (int) $pair['section_id'];
            $k = $prog . ':' . $secId;
            if (isset($seen[$k])) {
                continue;
            }
            $seen[$k] = true;

            $delivStmt->execute([$prog, $secId, $cycleId]);
            $statuses = $delivStmt->fetchAll(PDO::FETCH_COLUMN);
            $allFinal = $statuses !== [] && !in_array('Not Started', $statuses, true) && !in_array('Drafting', $statuses, true) && !in_array('For Review', $statuses, true);
            $anyActive = false;
            foreach ($statuses as $st) {
                if ($st !== 'Not Started') {
                    $anyActive = true;
                }
            }
            $newCritStatus = $allFinal ? 'COMPLIED' : ($anyActive ? 'IN_PROGRESS' : 'PENDING');
            $updRow->execute([$cycleId, $prog, $secId, $newCritStatus]);
        }

        $totStmt = $this->pdo->prepare('SELECT COUNT(*) FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL');
        $totStmt->execute([$cycleId]);
        $tot = (int) $totStmt->fetchColumn();

        $finStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL AND v4_status = 'Finalized'");
        $finStmt->execute([$cycleId]);
        $fin = (int) $finStmt->fetchColumn();

        $ptsStmt = $this->pdo->prepare('SELECT COALESCE(SUM(' . self::SQL_POINTS_EXPR . '), 0) FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL');
        $ptsStmt->execute([$cycleId]);
        $pts = (float) $ptsStmt->fetchColumn();
        return [
            'overall_total' => $tot,
            'overall_finalized' => $fin,
            'overall_pct' => $tot > 0 ? round(($pts / $tot) * 100, 1) : 0.0,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function fetchDeliverable(int $deliverableId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.*, o.full_name AS lead_name, co.full_name AS co_owner_name, rr.full_name AS requested_to_name, rrc.full_name AS requested_co_owner_name
             FROM v3_deliverables d
             INNER JOIN officers o ON o.officer_id = d.lead_officer_id
             LEFT JOIN officers co ON co.officer_id = d.co_owner_officer_id
             LEFT JOIN officers rr ON rr.officer_id = d.reassignment_requested_to_officer_id
             LEFT JOIN officers rrc ON rrc.officer_id = d.reassignment_requested_co_owner_officer_id
             WHERE d.deliverable_id = ?'
        );
        $stmt->execute([$deliverableId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('Deliverable not found.', 404);
        }
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveOfficers(): array
    {
        return $this->pdo->query('SELECT officer_id, full_name, institutional_title FROM officers WHERE is_active = 1 ORDER BY full_name ASC')->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function logAudit(int $actorId, string $eventType, array $detail): void
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $this->pdo->prepare(
            'INSERT INTO security_audit_logs (actor_officer_id, event_type, detail_json, ip_address)
             VALUES (?, ?, ?, ?)'
        )->execute([
            $actorId > 0 ? $actorId : null,
            $eventType,
            json_encode($detail, JSON_UNESCAPED_SLASHES),
            $ip,
        ]);
    }

    private function insertComment(int $deliverableId, int $officerId, string $tag, string $body): int
    {
        $stmt = $this->pdo->prepare('INSERT INTO v4_deliverable_comments (deliverable_id, officer_id, tag, body) VALUES (?, ?, ?, ?)');
        $stmt->execute([$deliverableId, $officerId, $tag, $body]);
        return (int) $this->pdo->lastInsertId();
    }

    private function officerName(int $officerId): string
    {
        $stmt = $this->pdo->prepare('SELECT full_name FROM officers WHERE officer_id = ?');
        $stmt->execute([$officerId]);
        return (string) ($stmt->fetchColumn() ?: 'Officer #' . $officerId);
    }

    private function validateHttpsOrEmpty(string $url, string $label): string
    {
        $trimmed = trim($url);
        if ($trimmed === '') {
            return '';
        }
        if (strlen($trimmed) > 512 || preg_match('/[\s\x00-\x1f]/', $trimmed) === 1 || !str_starts_with(strtolower($trimmed), 'https://') || filter_var($trimmed, FILTER_VALIDATE_URL) === false) {
            throw new RuntimeException($label . ' must be a valid https:// URL without spaces.', 422);
        }
        $parts = parse_url($trimmed);
        if (!is_array($parts) || isset($parts['user']) || isset($parts['pass']) || empty($parts['host'])) {
            throw new RuntimeException($label . ' must be a valid https:// URL without embedded credentials.', 422);
        }
        return $trimmed;
    }

    private function validateIsoDate(string $date, string $label): string
    {
        $trimmed = trim($date);
        if ($trimmed === '') {
            return '2027-01-09';
        }
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $trimmed, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw new RuntimeException($label . ' must be a valid ISO date (e.g. 2027-01-09).', 422);
        }
        return $trimmed;
    }

    private function assertActiveOfficer(int $officerId, string $label): int
    {
        $stmt = $this->pdo->prepare('SELECT officer_id FROM officers WHERE officer_id = ? AND is_active = 1');
        $stmt->execute([$officerId]);
        if (!$stmt->fetchColumn()) {
            throw new RuntimeException($label . ' must be an active officer.', 422);
        }
        return $officerId;
    }
}
