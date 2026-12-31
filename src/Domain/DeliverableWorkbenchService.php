<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class DeliverableWorkbenchService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, string> $filters
     * @param array<string, mixed> $session
     * @return array<int, array<string, mixed>>
     */
    public function listDeliverables(array $filters, array $session): array
    {
        $where = ['1=1'];
        $params = [];
        $tab = $filters['tab'] ?? 'all';
        $officerId = (int) ($session['officer_id'] ?? 0);

        if ($tab === 'my' && $officerId > 0) {
            $where[] = 'd.lead_officer_id = ?';
            $params[] = $officerId;
        } elseif ($tab === 'queue') {
            $where[] = "d.stage IN ('SIGNED', 'GDRIVE')";
        }

        if (!empty($filters['ltr'])) {
            $where[] = 'd.ltr_code = ?';
            $params[] = $filters['ltr'];
        }
        if (!empty($filters['program'])) {
            $where[] = 'FIND_IN_SET(?, d.program_scope) > 0';
            $params[] = $filters['program'];
        }
        if (!empty($filters['search'])) {
            $q = '%' . $filters['search'] . '%';
            $where[] = '(d.doc_code LIKE ? OR d.finding_summary LIKE ? OR d.required_artifact LIKE ? OR d.item_code LIKE ?)';
            array_push($params, $q, $q, $q, $q);
        }

        $sql = 'SELECT d.*, o.full_name AS lead_name, o.institutional_title AS lead_title, o.dual_hat_conflict_keys
                FROM v3_deliverables d
                INNER JOIN officers o ON o.officer_id = d.lead_officer_id
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY d.ltr_code ASC, d.deliverable_id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();

        foreach ($rows as &$r) {
            $r['next_reviewer_hint'] = self::nextEligibleReviewerHint($r);
        }
        return $rows;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function listQuarantinedFiles(string $statusFilter = ''): array
    {
        $sql = "SELECT * FROM v3_mirror_files WHERE hygiene_status IN ('QUARANTINED', 'LEGACY_DOC_WARNING')";
        $params = [];
        if (in_array($statusFilter, ['QUARANTINED', 'LEGACY_DOC_WARNING'], true)) {
            $sql = 'SELECT * FROM v3_mirror_files WHERE hygiene_status = ?';
            $params[] = $statusFilter;
        }
        $sql .= " ORDER BY FIELD(hygiene_status, 'QUARANTINED', 'LEGACY_DOC_WARNING'), top_folder, file_name LIMIT 200";
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, mixed> $session
     */
    public function updateDeliverable(int $deliverableId, array $post, array $session): void
    {
        $stmt = $this->pdo->prepare('SELECT * FROM v3_deliverables WHERE deliverable_id = ?');
        $stmt->execute([$deliverableId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Deliverable not found.', 404);
        }

        $actorId = (int) ($session['officer_id'] ?? 0);
        if (!$this->canEditDeliverable($actorId, $row)) {
            throw new RuntimeException('Only the assigned Lead PIC, Joint PIC, or Committee Admin can update this deliverable.', 403);
        }

        $stage = (string) ($post['stage'] ?? $row['stage']);
        if (!in_array($stage, ['DRAFT', 'SIGNED', 'GDRIVE'], true)) {
            $stage = (string) $row['stage'];
        }

        $forReviewUrl = trim((string) ($post['for_review_url'] ?? $row['for_review_url']));
        $finalizedUrl = trim((string) ($post['finalized_url'] ?? $row['finalized_url']));
        $wetSigned = !empty($post['wet_signed_physical']) ? 1 : 0;
        $leadSignedAt = !empty($post['mark_lead_signed']) || $stage !== 'DRAFT'
            ? ($row['lead_signed_at'] ?? gmdate('Y-m-d H:i:s'))
            : $row['lead_signed_at'];
        $jointSignedAt = !empty($post['mark_joint_signed'])
            ? ($row['joint_signed_at'] ?? gmdate('Y-m-d H:i:s'))
            : $row['joint_signed_at'];

        if ($stage === 'GDRIVE' && $finalizedUrl === '') {
            throw new RuntimeException('Attach the Finalized/ Google Drive PDF link before marking stage as GDrive.', 422);
        }

        $syncStatus = (string) $row['sync_status'];
        if (!empty($post['resolve_conflict'])) {
            $syncStatus = 'SYNCED';
        }

        $upd = $this->pdo->prepare(
            'UPDATE v3_deliverables
             SET stage = ?, for_review_url = ?, finalized_url = ?, wet_signed_physical = ?,
                 lead_signed_at = ?, joint_signed_at = ?, sync_status = ?, locked_pdf_verified = ?
             WHERE deliverable_id = ?'
        );
        $upd->execute([
            $stage,
            substr($forReviewUrl, 0, 512),
            substr($finalizedUrl, 0, 512),
            $wetSigned,
            $leadSignedAt,
            $jointSignedAt,
            $syncStatus,
            $finalizedUrl !== '' ? 1 : (int) $row['locked_pdf_verified'],
            $deliverableId,
        ]);

        $this->logAudit($actorId, 'DELIVERABLE_UPDATE', $deliverableId, 'Stage=' . $stage);
    }

    /**
     * 1-click Committee Gate Sign-Off enforcing the 4 Dual-Hat Anti-Self-Review rules.
     *
     * @param array<string, mixed> $session
     */
    public function signOffGate(int $deliverableId, array $session, string $decision, string $notes = ''): void
    {
        $stmt = $this->pdo->prepare(
            'SELECT d.*, o.dual_hat_conflict_keys FROM v3_deliverables d INNER JOIN officers o ON o.officer_id = d.lead_officer_id WHERE d.deliverable_id = ?'
        );
        $stmt->execute([$deliverableId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new RuntimeException('Deliverable not found.', 404);
        }

        $reviewerId = (int) ($session['officer_id'] ?? 0);
        if ($reviewerId === (int) $row['lead_officer_id']) {
            throw new RuntimeException('Anti-self-review rule: the Lead PIC cannot approve their own deliverable.', 403);
        }

        $revRow = $this->pdo->prepare('SELECT dual_hat_conflict_keys FROM officers WHERE officer_id = ?');
        $revRow->execute([$reviewerId]);
        $revKeys = json_decode((string) ($revRow->fetchColumn() ?: '[]'), true) ?: [];
        $leadKeys = json_decode((string) ($row['dual_hat_conflict_keys'] ?: '[]'), true) ?: [];

        if (in_array('IICT_COCHAIR', $revKeys, true) && str_contains((string) $row['program_scope'], 'BSCS')) {
            throw new RuntimeException('Dual-hat conflict: IICT Co-Chair cannot self-review IICT/MIS deliverables.', 403);
        }
        if (in_array('IICT_SECR', $revKeys, true) && str_contains((string) $row['program_scope'], 'BSEMC')) {
            throw new RuntimeException('Dual-hat conflict: BSEMC Chair cannot self-review BSEMC deliverables.', 403);
        }
        if (in_array('VPAA_SUPERVISED', $revKeys, true) && in_array('VPAA_SUPERVISED', $leadKeys, true)) {
            throw new RuntimeException('Dual-hat conflict: VPAA cannot self-approve VPAA-supervised deliverables.', 403);
        }

        if ($row['hygiene_gate_status'] === 'BLOCKED') {
            throw new RuntimeException('Hygiene Gate Blocked: resolve quarantined leaks before Committee sign-off.', 422);
        }

        if ($decision === 'RETURN') {
            $this->pdo->prepare("UPDATE v3_deliverables SET stage = 'DRAFT', reviewer_officer_id = ?, reviewed_at = UTC_TIMESTAMP(), review_notes = ? WHERE deliverable_id = ?")
                ->execute([$reviewerId, substr($notes, 0, 500), $deliverableId]);
            $this->logAudit($reviewerId, 'DELIVERABLE_RETURNED', $deliverableId, $notes);
            return;
        }

        $nextGate = min(5, ((int) $row['current_gate']) + 1);
        $newStage = $nextGate >= 5 ? 'COMMITTEE_VERIFIED' : (string) $row['stage'];
        $this->pdo->prepare(
            'UPDATE v3_deliverables SET current_gate = ?, stage = ?, reviewer_officer_id = ?, reviewed_at = UTC_TIMESTAMP(), review_notes = ? WHERE deliverable_id = ?'
        )->execute([$nextGate, $newStage, $reviewerId, substr($notes, 0, 500), $deliverableId]);

        $this->logAudit($reviewerId, 'DELIVERABLE_GATE_APPROVED', $deliverableId, 'Gate=' . $nextGate);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nextEligibleReviewerHint(array $row): string
    {
        $scope = (string) ($row['program_scope'] ?? '');
        if (str_contains($scope, 'BSEMC')) {
            return 'IMPS Co-Chair (Dr. Valera) or VPAA (Dr. Maligaya)';
        }
        if (str_contains($scope, 'BSCS') || str_contains($scope, 'BSIS')) {
            return 'IMPS Co-Chair (Dr. Valera) or Independent Counter-Signer (VP Aspecto)';
        }
        return 'Independent Counter-Signer (VP Aspecto) or IQAA Chair';
    }

    /**
     * @param array<string, mixed> $row
     */
    private function canEditDeliverable(int $actorId, array $row): bool
    {
        if ($actorId === (int) $row['lead_officer_id']) {
            return true;
        }
        $stmt = $this->pdo->prepare("SELECT COUNT(*) FROM officer_roles WHERE officer_id = ? AND role_code IN ('MIS_ADMIN', 'CHAIRPERSON', 'SECRETARIAT')");
        $stmt->execute([$actorId]);
        return (int) $stmt->fetchColumn() > 0;
    }

    private function logAudit(int $actorId, string $action, int $entityId, string $detail): void
    {
        try {
            $stmt = $this->pdo->prepare(
                "INSERT INTO audit_log (actor_officer_id, action_type, target_table, target_id, details_json)
                 VALUES (?, ?, 'v3_deliverables', ?, ?)"
            );
            $stmt->execute([$actorId, $action, $entityId, json_encode(['detail' => $detail])]);
        } catch (\Throwable) {
            // Keep workflow resilient if audit_log schema varies
        }
    }
}
