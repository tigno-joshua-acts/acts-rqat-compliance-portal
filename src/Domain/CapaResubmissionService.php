<?php

declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class CapaResubmissionService
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly HygieneScannerService $hygiene
    ) {
    }

    /**
     * @param array<string, mixed> $data
     */
    public function ingestEvaluation(int $applicationId, array $data): int
    {
        $ref = trim((string) ($data['ched_reference_no'] ?? ''));
        $evalDate = trim((string) ($data['evaluation_date'] ?? ''));
        $evaluators = trim((string) ($data['evaluators_list'] ?? ''));
        $action = strtoupper(trim((string) ($data['overall_action'] ?? 'HELD_IN_ABEYANCE')));
        $errata = trim((string) ($data['ched_errata_notes'] ?? ''));
        $createdBy = (int) ($data['created_by'] ?? 0);

        if ($ref === '' || $evalDate === '' || $evaluators === '' || $createdBy <= 0) {
            throw new RuntimeException('CHED reference, evaluation date, evaluators, and creator officer are required.', 422);
        }
        if (!in_array($action, ['HELD_IN_ABEYANCE', 'FOR_COMPLIANCE', 'RECOMMENDED'], true)) {
            throw new RuntimeException('Invalid overall RQAT action.', 422);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO rqat_evaluations (application_id, ched_reference_no, evaluation_date, evaluators_list, overall_action, ched_errata_notes, created_by_officer_id)
             VALUES (:app_id, :ref, :eval_date, :evaluators, :action, :errata, :created_by)'
        );
        $stmt->execute([
            ':app_id' => $applicationId,
            ':ref' => $ref,
            ':eval_date' => $evalDate,
            ':evaluators' => $evaluators,
            ':action' => $action,
            ':errata' => $errata !== '' ? $errata : null,
            ':created_by' => $createdBy,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, mixed> $data
     */
    public function addFinding(int $evaluationId, int $applicationId, array $data): int
    {
        $code = strtoupper(trim((string) ($data['finding_code'] ?? '')));
        $part = strtoupper(trim((string) ($data['instrument_part'] ?? 'PART_I')));
        $pageCitation = trim((string) ($data['page_citation'] ?? ''));
        $rowRef = trim((string) ($data['instrument_row_ref'] ?? ''));
        $remark = trim((string) ($data['rqat_remark'] ?? ''));
        $deliverable = trim((string) ($data['atomic_deliverable'] ?? ''));
        $leadPic = (int) ($data['lead_pic_officer_id'] ?? 0);
        $jointPic = isset($data['joint_pic_officer_id']) && (int) $data['joint_pic_officer_id'] > 0
            ? (int) $data['joint_pic_officer_id']
            : null;
        $targetDate = trim((string) ($data['target_date'] ?? ''));
        $directiveRef = trim((string) ($data['directive_ref'] ?? ''));
        $stagedPath = trim((string) ($data['staged_file_path'] ?? ''));
        $gdriveUrl = trim((string) ($data['gdrive_url'] ?? ''));
        $viewerVerified = !empty($data['viewer_access_verified']) ? 1 : 0;

        if ($code === '' || $pageCitation === '' || $rowRef === '' || $remark === '' || $deliverable === '' || $leadPic <= 0 || $targetDate === '' || $directiveRef === '') {
            throw new RuntimeException('All CAPA finding fields, Lead PIC, target date, and directive ref are required.', 422);
        }
        if (!in_array($part, ['PART_I', 'PART_II'], true)) {
            throw new RuntimeException('Instrument part must be PART_I or PART_II.', 422);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO capa_findings
                (evaluation_id, application_id, finding_code, instrument_part, page_citation, instrument_row_ref,
                 rqat_remark, atomic_deliverable, lead_pic_officer_id, joint_pic_officer_id, target_date,
                 directive_ref, staged_file_path, gdrive_url, viewer_access_verified)
             VALUES
                (:eval_id, :app_id, :code, :part, :page_cit, :row_ref,
                 :remark, :deliv, :lead_pic, :joint_pic, :target_date,
                 :dir_ref, :staged, :gdrive, :viewer)'
        );
        $stmt->execute([
            ':eval_id' => $evaluationId,
            ':app_id' => $applicationId,
            ':code' => $code,
            ':part' => $part,
            ':page_cit' => $pageCitation,
            ':row_ref' => $rowRef,
            ':remark' => $remark,
            ':deliv' => $deliverable,
            ':lead_pic' => $leadPic,
            ':joint_pic' => $jointPic,
            ':target_date' => $targetDate,
            ':dir_ref' => $directiveRef,
            ':staged' => $stagedPath !== '' ? $stagedPath : null,
            ':gdrive' => $gdriveUrl !== '' ? $gdriveUrl : null,
            ':viewer' => $viewerVerified,
        ]);

        return (int) $this->pdo->lastInsertId();
    }

    public function advanceLifecycle(int $findingId, string $stage, string $status): void
    {
        $stage = strtoupper(trim($stage));
        $status = strtoupper(trim($status));
        if (!in_array($stage, ['DRAFT', 'SIGNED', 'GDRIVE'], true) || !in_array($status, ['PENDING', 'DONE'], true)) {
            throw new RuntimeException('Invalid lifecycle stage or status.', 422);
        }

        $stmt = $this->pdo->prepare('SELECT draft_status, signed_status FROM capa_findings WHERE finding_id = :id');
        $stmt->execute([':id' => $findingId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('CAPA finding not found.', 404);
        }

        if ($stage === 'SIGNED' && $status === 'DONE' && (string) $row['draft_status'] !== 'DONE') {
            throw new RuntimeException('LIFECYCLE_ORDER: Draft must be DONE before Signed.', 422);
        }
        if ($stage === 'GDRIVE' && $status === 'DONE' && (string) $row['signed_status'] !== 'DONE') {
            throw new RuntimeException('LIFECYCLE_ORDER: Signed must be DONE before GDrive.', 422);
        }

        $col = match ($stage) {
            'DRAFT' => 'draft_status',
            'SIGNED' => 'signed_status',
            'GDRIVE' => 'gdrive_status',
        };
        $upd = $this->pdo->prepare("UPDATE capa_findings SET {$col} = :status WHERE finding_id = :id");
        $upd->execute([':status' => $status, ':id' => $findingId]);
    }

    public function updateFindingStaging(int $findingId, string $stagedPath, string $gdriveUrl, bool $viewerVerified): void
    {
        $stmt = $this->pdo->prepare(
            'UPDATE capa_findings
             SET staged_file_path = :staged, gdrive_url = :gdrive, viewer_access_verified = :viewer
             WHERE finding_id = :id'
        );
        $stmt->execute([
            ':staged' => trim($stagedPath) !== '' ? trim($stagedPath) : null,
            ':gdrive' => trim($gdriveUrl) !== '' ? trim($gdriveUrl) : null,
            ':viewer' => $viewerVerified ? 1 : 0,
            ':id' => $findingId,
        ]);
    }

    /**
     * @return array{directive_ref: string, pic_officer_id: int, form_code: string, overdue_count: int, checklist: list<array<string, mixed>>}
     */
    public function generatePicDirective(int $evaluationId, int $picOfficerId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT finding_id, finding_code, instrument_part, page_citation, instrument_row_ref,
                    atomic_deliverable, target_date, directive_ref, draft_status, signed_status, gdrive_status
             FROM capa_findings
             WHERE evaluation_id = :eval_id
               AND (lead_pic_officer_id = :pic_a OR joint_pic_officer_id = :pic_b)
             ORDER BY finding_code ASC'
        );
        $stmt->execute([':eval_id' => $evaluationId, ':pic_a' => $picOfficerId, ':pic_b' => $picOfficerId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $today = date('Y-m-d');
        $overdueCount = 0;
        $checklist = [];
        $directiveRef = 'ACTS-' . date('Y') . '-LTR-001';

        foreach ($rows as $r) {
            if ($directiveRef === 'ACTS-' . date('Y') . '-LTR-001' && (string) $r['directive_ref'] !== '') {
                $directiveRef = (string) $r['directive_ref'];
            }
            $allDone = $r['draft_status'] === 'DONE' && $r['signed_status'] === 'DONE' && $r['gdrive_status'] === 'DONE';
            $isOverdue = !$allDone && ((string) $r['target_date'] < $today);
            if ($isOverdue) {
                $overdueCount++;
            }
            $r['is_overdue'] = $isOverdue;
            $checklist[] = $r;
        }

        return [
            'directive_ref' => $directiveRef,
            'pic_officer_id' => $picOfficerId,
            'form_code' => 'ACTS-QA-FM-002',
            'overdue_count' => $overdueCount,
            'checklist' => $checklist,
        ];
    }

    /**
     * @return array{passed: bool, zero_byte_passed: bool, viewer_access_passed: bool, zero_external_metadata_passed: bool, issues: list<string>}
     */
    public function evaluateStagingHygiene(int $evaluationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM capa_findings WHERE evaluation_id = :eval_id ORDER BY finding_code ASC');
        $stmt->execute([':eval_id' => $evaluationId]);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $issues = [];
        $zeroBytePassed = true;
        $viewerPassed = true;
        $metadataPassed = true;

        if ($rows === []) {
            $zeroBytePassed = false;
            $issues[] = 'Evaluation has zero CAPA deliverables staged (empty canonical folder).';
        }

        foreach ($rows as $r) {
            $code = (string) $r['finding_code'];
            $path = (string) ($r['staged_file_path'] ?? '');
            $url = (string) ($r['gdrive_url'] ?? '');
            $viewer = (int) ($r['viewer_access_verified'] ?? 0) === 1;

            if ($path === '' || !is_file($path)) {
                $zeroBytePassed = false;
                $issues[] = "{$code}: Staged file is missing.";
            } else {
                $size = filesize($path);
                if ($size === false || $size <= 0) {
                    $zeroBytePassed = false;
                    $issues[] = "{$code}: Staged file is 0-byte.";
                } else {
                    if (str_ends_with(strtolower($path), '.pdf')) {
                        try {
                            $this->hygiene->assertValidPdf($path);
                        } catch (RuntimeException $e) {
                            $zeroBytePassed = false;
                            $issues[] = "{$code}: " . $e->getMessage();
                        }
                    }
                    $scan = $this->hygiene->scanFile($path);
                    if (!$scan['passed']) {
                        $metadataPassed = false;
                        $issues[] = "{$code}: External/forbidden metadata leak detected (" . $scan['finding_count'] . ' finding(s)).';
                    }
                }
            }

            if ($url === '' || !str_starts_with($url, 'https://')) {
                $viewerPassed = false;
                $issues[] = "{$code}: Invalid or missing HTTPS Google Drive link.";
            }
            if (!$viewer) {
                $viewerPassed = false;
                $issues[] = "{$code}: Incognito Viewer access is not verified.";
            }
        }

        return [
            'passed' => $zeroBytePassed && $viewerPassed && $metadataPassed && $issues === [],
            'zero_byte_passed' => $zeroBytePassed,
            'viewer_access_passed' => $viewerPassed,
            'zero_external_metadata_passed' => $metadataPassed,
            'issues' => $issues,
        ];
    }

    public function recordMockWalkthrough(int $findingId, string $mockStatus, string $mockRemarks): void
    {
        $mockStatus = strtoupper(trim($mockStatus));
        if (!in_array($mockStatus, ['PENDING', 'COMPLIED', 'NOT_COMPLIED'], true)) {
            throw new RuntimeException('Invalid mock walkthrough status.', 422);
        }

        $stmt = $this->pdo->prepare(
            'UPDATE capa_findings SET mock_status = :status, mock_remarks = :remarks WHERE finding_id = :id'
        );
        $stmt->execute([
            ':status' => $mockStatus,
            ':remarks' => trim($mockRemarks) !== '' ? trim($mockRemarks) : null,
            ':id' => $findingId,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    public function signGateCHardening(int $applicationId, int $evaluationId, int $signedByOfficerId): array
    {
        $hygiene = $this->evaluateStagingHygiene($evaluationId);

        $stmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM capa_findings WHERE evaluation_id = :eval_id AND mock_status <> 'COMPLIED'"
        );
        $stmt->execute([':eval_id' => $evaluationId]);
        $openBlockers = (int) $stmt->fetchColumn();

        $status = ($hygiene['passed'] && $openBlockers === 0) ? 'SIGNED_READY' : 'BLOCKED';

        $upsert = $this->pdo->prepare(
            'INSERT INTO gate_c_hardening_reports
                (application_id, evaluation_id, zero_byte_check_passed, viewer_access_passed, zero_external_metadata_passed, mock_blockers_count, signed_by_officer_id, status)
             VALUES (:app_id, :eval_id, :zb, :va, :zm, :mb, :officer_id, :status)
             ON DUPLICATE KEY UPDATE
                zero_byte_check_passed = VALUES(zero_byte_check_passed),
                viewer_access_passed = VALUES(viewer_access_passed),
                zero_external_metadata_passed = VALUES(zero_external_metadata_passed),
                mock_blockers_count = VALUES(mock_blockers_count),
                signed_by_officer_id = VALUES(signed_by_officer_id),
                signed_at = CURRENT_TIMESTAMP,
                status = VALUES(status)'
        );
        $upsert->execute([
            ':app_id' => $applicationId,
            ':eval_id' => $evaluationId,
            ':zb' => $hygiene['zero_byte_passed'] ? 1 : 0,
            ':va' => $hygiene['viewer_access_passed'] ? 1 : 0,
            ':zm' => $hygiene['zero_external_metadata_passed'] ? 1 : 0,
            ':mb' => $openBlockers,
            ':officer_id' => $signedByOfficerId,
            ':status' => $status,
        ]);

        return [
            'application_id' => $applicationId,
            'evaluation_id' => $evaluationId,
            'status' => $status,
            'mock_blockers_count' => $openBlockers,
            'hygiene' => $hygiene,
        ];
    }

    /**
     * @return array{cover_letter: string, omnibus_affidavit: string, access_directory: list<array<string, mixed>>, instrument_documents_required: list<array<string, mixed>>}
     */
    public function exportResubmissionPacket(int $applicationId, int $evaluationId): array
    {
        $gateStmt = $this->pdo->prepare('SELECT status FROM gate_c_hardening_reports WHERE evaluation_id = :eval_id');
        $gateStmt->execute([':eval_id' => $evaluationId]);
        $gateStatus = (string) ($gateStmt->fetchColumn() ?: 'MISSING');
        if ($gateStatus !== 'SIGNED_READY') {
            throw new RuntimeException('GATE_C_BLOCKED: Gate C Hardening Report is not SIGNED_READY.', 422);
        }

        $hygiene = $this->evaluateStagingHygiene($evaluationId);
        if (!$hygiene['passed']) {
            throw new RuntimeException('GATE_C_BLOCKED: Staging hygiene checks failed.', 422);
        }

        $evalStmt = $this->pdo->prepare('SELECT * FROM rqat_evaluations WHERE evaluation_id = :eval_id AND application_id = :app_id');
        $evalStmt->execute([':eval_id' => $evaluationId, ':app_id' => $applicationId]);
        $eval = $evalStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($eval)) {
            throw new RuntimeException('Evaluation record not found.', 404);
        }

        $fStmt = $this->pdo->prepare('SELECT * FROM capa_findings WHERE evaluation_id = :eval_id ORDER BY finding_code ASC');
        $fStmt->execute([':eval_id' => $evaluationId]);
        $findings = $fStmt->fetchAll(PDO::FETCH_ASSOC);

        foreach ($findings as $f) {
            if ((string) $f['mock_status'] !== 'COMPLIED') {
                throw new RuntimeException('GATE_C_BLOCKED: Mock walkthrough finding ' . $f['finding_code'] . ' is not COMPLIED.', 422);
            }
        }

        $errata = trim((string) ($eval['ched_errata_notes'] ?? ''));
        $coverLetter = "FORMAL COMPLIANCE COVER LETTER\n"
            . 'CHED Reference No.: ' . $eval['ched_reference_no'] . "\n"
            . 'Evaluation Date: ' . $eval['evaluation_date'] . "\n"
            . 'Evaluators: ' . $eval['evaluators_list'] . "\n"
            . 'Action Addressed: ' . $eval['overall_action'] . "\n"
            . ($errata !== '' ? 'Respectfully Noted Errata: ' . $errata . "\n" : '')
            . 'Total Remediated Deliverables: ' . count($findings);

        $omnibus = "Omnibus Affidavit of Authenticity & Compliance\n"
            . 'We attest that all ' . count($findings) . ' resubmitted compliance artifacts under '
            . $eval['ched_reference_no'] . ' are authentic, verified for Viewer access, and free of discrepancies.';

        $directory = [];
        $instrumentRows = [];
        foreach ($findings as $f) {
            $directory[] = [
                'finding_code' => $f['finding_code'],
                'directive_ref' => $f['directive_ref'],
                'gdrive_url' => $f['gdrive_url'],
                'viewer_access_verified' => (int) $f['viewer_access_verified'] === 1,
            ];
            $instrumentRows[] = [
                'instrument_part' => $f['instrument_part'],
                'page_citation' => $f['page_citation'],
                'instrument_row_ref' => $f['instrument_row_ref'],
                'documents_required_url' => $f['gdrive_url'],
                'mock_status' => $f['mock_status'],
            ];
        }

        return [
            'cover_letter' => $coverLetter,
            'omnibus_affidavit' => $omnibus,
            'access_directory' => $directory,
            'instrument_documents_required' => $instrumentRows,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listEvaluations(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM rqat_evaluations WHERE application_id = :app_id ORDER BY evaluation_id DESC');
        $stmt->execute([':app_id' => $applicationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listFindings(int $evaluationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM capa_findings WHERE evaluation_id = :eval_id ORDER BY finding_code ASC');
        $stmt->execute([':eval_id' => $evaluationId]);
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
