<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class CommitteeWorkflowService
{
    public const ORIGIN_UNITS = ['IICT', 'IMPS', 'OSAS', 'REGISTRAR', 'MIS', 'VPAA', 'FINANCE', 'LIBRARY'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param list<int> $jointPicIds
     */
    public function createItem(
        int $applicationId,
        string $title,
        string $originUnit,
        int $leadPicOfficerId,
        array $jointPicIds = [],
        string $workingDriveUrl = '',
        ?int $artifactId = null
    ): int {
        $unit = strtoupper(trim($originUnit));
        $cleanTitle = trim($title);
        if ($cleanTitle === '' || !in_array($unit, self::ORIGIN_UNITS, true)) {
            throw new InvalidArgumentException('Valid title and origin unit are required.');
        }

        $jointJson = json_encode(array_values(array_unique(array_map('intval', $jointPicIds))), JSON_THROW_ON_ERROR);
        $stmt = $this->pdo->prepare(
            'INSERT INTO workflow_items
             (application_id, artifact_id, title, origin_unit, lead_pic_officer_id, joint_pic_officer_ids_json, current_gate, gate_status, working_drive_url)
             VALUES (?, ?, ?, ?, ?, ?, 1, "IN_PROGRESS", ?)'
        );
        $stmt->execute([$applicationId, $artifactId, $cleanTitle, $unit, $leadPicOfficerId, $jointJson, trim($workingDriveUrl)]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>
     */
    public function getItem(int $workflowItemId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM workflow_items WHERE workflow_item_id = ?');
        $stmt->execute([$workflowItemId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new InvalidArgumentException('Workflow item not found.');
        }
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listItems(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM workflow_items WHERE application_id = ? ORDER BY workflow_item_id DESC');
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @param list<int> $jointPicIds
     * @return array{
     *   requires_vp_sas_countersign: bool,
     *   gate2_secretariat_unit: string,
     *   gate3_reviewer_unit: string,
     *   gate5_mis_verifier: string,
     *   excluded_officer_ids: list<int>
     * }
     */
    public function resolveGateReviewers(string $originUnit, int $leadPicOfficerId, array $jointPicIds): array
    {
        $unit = strtoupper(trim($originUnit));
        $excluded = array_values(array_unique(array_merge([$leadPicOfficerId], array_map('intval', $jointPicIds))));

        $gate2Unit = $unit === 'IICT' ? 'IMPS' : ($unit === 'IMPS' ? 'IICT' : 'IICT_OR_IMPS');
        $gate3Unit = match ($unit) {
            'IICT' => 'IMPS_DEAN',
            'IMPS' => 'IICT_DEAN',
            'OSAS', 'REGISTRAR' => 'NON_SELF_LINE_VP_OR_DEAN',
            default => 'CO_CHAIR_DEAN_OR_LINE_VP',
        };

        return [
            'requires_vp_sas_countersign' => $unit === 'VPAA',
            'gate2_secretariat_unit' => $gate2Unit,
            'gate3_reviewer_unit' => $gate3Unit,
            'gate5_mis_verifier' => $unit === 'MIS' ? 'SECRETARIAT' : 'MIS',
            'excluded_officer_ids' => $excluded,
        ];
    }

    public function advanceGate(int $workflowItemId, int $actorOfficerId, string $remarks = ''): int
    {
        $item = $this->getItem($workflowItemId);
        $gate = (int) $item['current_gate'];
        $leadId = (int) $item['lead_pic_officer_id'];
        $jointIds = json_decode((string) ($item['joint_pic_officer_ids_json'] ?? '[]'), true);
        if (!is_array($jointIds)) {
            $jointIds = [];
        }
        $authors = array_values(array_unique(array_merge([$leadId], array_map('intval', $jointIds))));

        // Anti-self-review enforcement at Gates 2, 3, 4, 5
        if ($gate >= 2 && in_array($actorOfficerId, $authors, true)) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: Author or Joint-PIC cannot review or clear their own deliverable.');
        }

        // Check unit-level dual-hat conflict at Gate 2 (Secretariat) & Gate 3 (Dean/Line-VP)
        $actorName = $this->officerName($actorOfficerId);
        $originUnit = (string) $item['origin_unit'];
        if ($gate === 2 && $originUnit === 'IICT' && str_contains($actorName, 'Tigno')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: IICT Secretariat cannot QC IICT deliverable at Gate 2.');
        }
        if ($gate === 2 && $originUnit === 'IMPS' && str_contains($actorName, 'Buenaventura')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: IMPS Secretariat cannot QC IMPS deliverable at Gate 2.');
        }
        if ($gate === 3 && $originUnit === 'IICT' && str_contains($actorName, 'Yamson')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: IICT Co-Chair Dean cannot review IICT deliverable at Gate 3.');
        }
        if ($gate === 3 && $originUnit === 'IMPS' && str_contains($actorName, 'Valera')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: IMPS Co-Chair Dean cannot review IMPS deliverable at Gate 3.');
        }
        if ($gate === 3 && $originUnit === 'OSAS' && str_contains($actorName, 'Amergo')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: OSAS Head cannot review OSAS deliverable at Gate 3.');
        }
        if ($gate === 3 && $originUnit === 'REGISTRAR' && str_contains($actorName, 'Caindoy')) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: Registrar cannot review Registrar deliverable at Gate 3.');
        }

        $nextGate = min(5, $gate + 1);
        $status = ($gate === 5) ? 'CLEARED' : 'IN_PROGRESS';
        $action = ($gate === 5) ? 'CLEARED' : 'ADVANCE';

        $upd = $this->pdo->prepare('UPDATE workflow_items SET current_gate = ?, gate_status = ? WHERE workflow_item_id = ?');
        $upd->execute([$nextGate, $status, $workflowItemId]);

        $log = $this->pdo->prepare(
            'INSERT INTO workflow_gate_logs (workflow_item_id, gate_no, action, actor_officer_id, remarks) VALUES (?, ?, ?, ?, ?)'
        );
        $log->execute([$workflowItemId, $gate, $action, $actorOfficerId, trim($remarks)]);

        return $nextGate;
    }

    public function requestChanges(int $workflowItemId, int $actorOfficerId, string $remarks): void
    {
        $item = $this->getItem($workflowItemId);
        $gate = (int) $item['current_gate'];
        if (trim($remarks) === '') {
            throw new InvalidArgumentException('Remarks are required when requesting changes.');
        }

        $this->pdo->prepare('UPDATE workflow_items SET current_gate = 1, gate_status = "CHANGES_REQUESTED" WHERE workflow_item_id = ?')
            ->execute([$workflowItemId]);
        $this->pdo->prepare('INSERT INTO workflow_gate_logs (workflow_item_id, gate_no, action, actor_officer_id, remarks) VALUES (?, ?, "CHANGES_REQUESTED", ?, ?)')
            ->execute([$workflowItemId, $gate, $actorOfficerId, trim($remarks)]);
    }

    /**
     * @return array{gate4_locked: bool, blocking_reasons: list<string>, summary: array<string, mixed>}
     */
    public function evaluateGate4Readiness(int $applicationId): array
    {
        $reasons = [];

        $inst = (new InstrumentEngineService($this->pdo))->evaluateReadiness($applicationId);
        if (!$inst['gate4_eligible']) {
            $reasons[] = 'Epic 2 CHED Instrument has open Statutory Blockers or NOT_COMPLIED rows.';
        }

        $hygieneStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM artifact_revisions r
             JOIN artifacts a ON a.artifact_id = r.artifact_id
             WHERE a.application_id = ? AND r.status = 'HYGIENE_BLOCKED'"
        );
        $hygieneStmt->execute([$applicationId]);
        if ((int) $hygieneStmt->fetchColumn() > 0) {
            $reasons[] = 'Epic 5 Vault has HYGIENE_BLOCKED artifact revisions.';
        }

        $curr = (new CurriculumService($this->pdo))->evaluateCurriculum($applicationId);
        if (!$curr['passed']) {
            $reasons[] = 'Epic 3 Curriculum has ' . count($curr['deficiencies']) . ' open deficiencies.';
        }
        $obtl = (new ObeIprService($this->pdo))->evaluateObtl($applicationId);
        if (!$obtl['passed']) {
            $reasons[] = 'Epic 3 OBTLP tracker has ' . count($obtl['deficiencies']) . ' open deficiencies.';
        }
        $obeIpr = (new ObeIprService($this->pdo))->evaluateObeIpr($applicationId);
        if (!$obeIpr['passed']) {
            $reasons[] = 'Epic 3 OBE/ISA or IPR Manual has ' . count($obeIpr['deficiencies']) . ' open deficiencies.';
        }

        $lead = (new LeadershipFacultyService($this->pdo))->evaluateLeadership($applicationId);
        if (!$lead['passed']) {
            $reasons[] = 'Epic 4 Leadership has ' . count($lead['deficiencies']) . ' open deficiencies.';
        }
        $fac = (new LeadershipFacultyService($this->pdo))->evaluateFacultyQuorumAndShares($applicationId);
        if (!$fac['passed']) {
            $reasons[] = 'Epic 4 Faculty Quorum/Shares has ' . count($fac['deficiencies']) . ' open deficiencies.';
        }
        $load = (new LoadInventoryService($this->pdo))->evaluateLoadsAndInventory($applicationId);
        if (!$load['passed']) {
            $reasons[] = 'Epic 4 Teaching Load/PC Inventory has ' . count($load['deficiencies']) . ' open deficiencies.';
        }
        $lib = (new LibraryLabCalculatorService($this->pdo))->evaluateLibrary($applicationId);
        if (!$lib['passed']) {
            $reasons[] = 'Epic 4 Library Assessment has ' . count($lib['deficiencies']) . ' open deficiencies.';
        }
        $lab = (new LibraryLabCalculatorService($this->pdo))->evaluateLab($applicationId);
        if (!$lab['passed']) {
            $reasons[] = 'Epic 4 Laboratory Assessment has ' . count($lab['deficiencies']) . ' open deficiencies.';
        }

        return [
            'gate4_locked' => $reasons !== [],
            'blocking_reasons' => $reasons,
            'summary' => [
                'instrument_eligible' => $inst['gate4_eligible'],
                'curriculum_passed' => $curr['passed'],
                'obtl_passed' => $obtl['passed'],
                'obe_ipr_passed' => $obeIpr['passed'],
                'leadership_passed' => $lead['passed'],
                'faculty_passed' => $fac['passed'],
                'load_passed' => $load['passed'],
                'library_passed' => $lib['passed'],
                'lab_passed' => $lab['passed'],
            ],
        ];
    }

    public function issueGate4Clearance(int $applicationId, int $chairOfficerId, ?int $counterSignerOfficerId = null): int
    {
        $readiness = $this->evaluateGate4Readiness($applicationId);
        if ($readiness['gate4_locked']) {
            throw new RuntimeException('GATE4_LOCKED: ' . implode(' | ', $readiness['blocking_reasons']));
        }
        if ($counterSignerOfficerId !== null && $counterSignerOfficerId === $chairOfficerId) {
            throw new RuntimeException('GATE_ROUTING_CONFLICT: Counter-signer cannot be the Chairperson.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO gate_clearances (application_id, cleared_by_officer_id, counter_signed_by_officer_id, summary_json)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                cleared_by_officer_id = VALUES(cleared_by_officer_id),
                counter_signed_by_officer_id = VALUES(counter_signed_by_officer_id),
                summary_json = VALUES(summary_json),
                cleared_at = CURRENT_TIMESTAMP'
        );
        $stmt->execute([
            $applicationId,
            $chairOfficerId,
            $counterSignerOfficerId,
            json_encode($readiness['summary'], JSON_THROW_ON_ERROR),
        ]);

        $idStmt = $this->pdo->prepare('SELECT clearance_id FROM gate_clearances WHERE application_id = ?');
        $idStmt->execute([$applicationId]);
        return (int) $idStmt->fetchColumn();
    }

    /**
     * @param list<int> $attendeeOfficerIds
     */
    public function recordMeeting(
        int $applicationId,
        string $meetingDate,
        string $agenda,
        array $attendeeOfficerIds,
        bool $gateHoldActive,
        string $holdReason,
        int $chairOfficerId
    ): int {
        $stmt = $this->pdo->prepare(
            'INSERT INTO committee_meetings
             (application_id, meeting_date, agenda, attendance_json, gate_hold_active, hold_reason, chair_officer_id)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $applicationId,
            $meetingDate,
            trim($agenda),
            json_encode(array_values(array_map('intval', $attendeeOfficerIds)), JSON_THROW_ON_ERROR),
            $gateHoldActive ? 1 : 0,
            trim($holdReason),
            $chairOfficerId,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    private function officerName(int $officerId): string
    {
        $stmt = $this->pdo->prepare('SELECT full_name FROM officers WHERE officer_id = ?');
        $stmt->execute([$officerId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }
}
