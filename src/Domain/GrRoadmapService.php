<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class GrRoadmapService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertPreIssuanceConversion(int $applicationId, array $input): int
    {
        $name = trim((string) ($input['full_name'] ?? ''));
        $role = trim((string) ($input['role_label'] ?? ''));
        $commRef = trim((string) ($input['commitment_ref'] ?? ''));
        $status = strtoupper(trim((string) ($input['status'] ?? 'PENDING')));
        if ($name === '' || $commRef === '' || !in_array($status, ['PENDING', 'CONVERTED'], true)) {
            throw new InvalidArgumentException('Valid name, commitment ref, and status are required.');
        }

        $cid = isset($input['conversion_id']) ? (int) $input['conversion_id'] : 0;
        if ($cid > 0) {
            $stmt = $this->pdo->prepare(
                'UPDATE pre_issuance_conversions
                 SET full_name = ?, role_label = ?, commitment_ref = ?, notarized_contract_ref = ?,
                     resignation_clearance_ref = ?, file_201_ref = ?, payroll_plantilla_ref = ?, status = ?
                 WHERE conversion_id = ? AND application_id = ?'
            );
            $stmt->execute([
                $name,
                $role,
                $commRef,
                trim((string) ($input['notarized_contract_ref'] ?? '')),
                trim((string) ($input['resignation_clearance_ref'] ?? '')),
                trim((string) ($input['file_201_ref'] ?? '')),
                trim((string) ($input['payroll_plantilla_ref'] ?? '')),
                $status,
                $cid,
                $applicationId,
            ]);
            return $cid;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO pre_issuance_conversions
             (application_id, full_name, role_label, commitment_ref, notarized_contract_ref,
              resignation_clearance_ref, file_201_ref, payroll_plantilla_ref, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $applicationId,
            $name,
            $role,
            $commRef,
            trim((string) ($input['notarized_contract_ref'] ?? '')),
            trim((string) ($input['resignation_clearance_ref'] ?? '')),
            trim((string) ($input['file_201_ref'] ?? '')),
            trim((string) ($input['payroll_plantilla_ref'] ?? '')),
            $status,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{passed: bool, pending_count: int}
     */
    public function evaluatePreIssuanceGate(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM pre_issuance_conversions WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $pending = 0;
        foreach ($stmt->fetchAll() as $r) {
            if ((string) $r['status'] !== 'CONVERTED'
                || trim((string) $r['notarized_contract_ref']) === ''
                || trim((string) $r['resignation_clearance_ref']) === ''
                || trim((string) $r['file_201_ref']) === ''
                || trim((string) $r['payroll_plantilla_ref']) === ''
            ) {
                $pending++;
            }
        }
        return ['passed' => $pending === 0, 'pending_count' => $pending];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertAnnualMilestone(int $applicationId, array $input): void
    {
        $ay = trim((string) ($input['academic_year'] ?? ''));
        $yr = (int) ($input['year_level'] ?? 1);
        $status = strtoupper(trim((string) ($input['status'] ?? 'PENDING')));
        if ($ay === '' || $yr < 1 || $yr > 4 || !in_array($status, ['PENDING', 'COMPLIED'], true)) {
            throw new InvalidArgumentException('Valid academic year, year level (1-4), and status are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO annual_rollout_milestones
             (application_id, academic_year, year_level, equipment_serial_verified, equipment_serial_numbers,
              library_titles_added, faculty_masters_milestone_met, student_accident_insurance_active, renewal_window_date, status)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                equipment_serial_verified = VALUES(equipment_serial_verified),
                equipment_serial_numbers = VALUES(equipment_serial_numbers),
                library_titles_added = VALUES(library_titles_added),
                faculty_masters_milestone_met = VALUES(faculty_masters_milestone_met),
                student_accident_insurance_active = VALUES(student_accident_insurance_active),
                renewal_window_date = VALUES(renewal_window_date),
                status = VALUES(status)'
        );
        $stmt->execute([
            $applicationId,
            $ay,
            $yr,
            !empty($input['equipment_serial_verified']) ? 1 : 0,
            trim((string) ($input['equipment_serial_numbers'] ?? '')),
            max(0, (int) ($input['library_titles_added'] ?? 0)),
            !empty($input['faculty_masters_milestone_met']) ? 1 : 0,
            !empty($input['student_accident_insurance_active']) ? 1 : 0,
            !empty($input['renewal_window_date']) ? (string) $input['renewal_window_date'] : null,
            $status,
        ]);
    }

    /**
     * @return array{passed: bool, incomplete_count: int}
     */
    public function evaluateAnnualRollout(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM annual_rollout_milestones WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $incomplete = 0;
        foreach ($stmt->fetchAll() as $r) {
            if (((int) $r['equipment_serial_verified']) !== 1
                || ((int) $r['faculty_masters_milestone_met']) !== 1
                || ((int) $r['student_accident_insurance_active']) !== 1
                || (string) $r['status'] !== 'COMPLIED'
            ) {
                $incomplete++;
            }
        }
        return ['passed' => $incomplete === 0, 'incomplete_count' => $incomplete];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertGrChecklist(int $applicationId, array $input): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO gr_conversion_checklists
             (application_id, capstone_outputs_verified, defense_panel_records_verified, notarized_ojt_moas_verified,
              audited_fs_3yr_verified, stakeholder_fee_consultation_verified)
             VALUES (?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                capstone_outputs_verified = VALUES(capstone_outputs_verified),
                defense_panel_records_verified = VALUES(defense_panel_records_verified),
                notarized_ojt_moas_verified = VALUES(notarized_ojt_moas_verified),
                audited_fs_3yr_verified = VALUES(audited_fs_3yr_verified),
                stakeholder_fee_consultation_verified = VALUES(stakeholder_fee_consultation_verified)'
        );
        $stmt->execute([
            $applicationId,
            !empty($input['capstone_outputs_verified']) ? 1 : 0,
            !empty($input['defense_panel_records_verified']) ? 1 : 0,
            !empty($input['notarized_ojt_moas_verified']) ? 1 : 0,
            !empty($input['audited_fs_3yr_verified']) ? 1 : 0,
            !empty($input['stakeholder_fee_consultation_verified']) ? 1 : 0,
        ]);
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, message: string}>}
     */
    public function evaluateGrConversionReadiness(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT program_code FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $programCode = strtoupper((string) ($appStmt->fetchColumn() ?: ''));

        $deficiencies = [];

        $libStmt = $this->pdo->prepare('SELECT titles_count FROM library_assessments WHERE application_id = ?');
        $libStmt->execute([$applicationId]);
        $titles = (int) ($libStmt->fetchColumn() ?: 0);
        if ($titles < 5000) {
            $deficiencies[] = ['code' => 'GR_LIBRARY_5000', 'message' => "GR requires >= 5,000 library titles (currently $titles)."];
        }

        if ($programCode === 'BSEMC') {
            $labStmt = $this->pdo->prepare('SELECT gpu_physically_commissioned FROM lab_assessments WHERE application_id = ?');
            $labStmt->execute([$applicationId]);
            $gpuOk = (int) ($labStmt->fetchColumn() ?: 0);
            if ($gpuOk !== 1) {
                $deficiencies[] = ['code' => 'GR_GPU_COMMISSIONED', 'message' => 'GR requires physically commissioned GPU workstations (no PO-only allowance).'];
            }
        }

        $facStmt = $this->pdo->prepare(
            "SELECT COUNT(*) FROM faculty_assignments a
             JOIN faculty_members f ON f.faculty_id = a.faculty_id
             WHERE a.application_id = ? AND a.course_category IN ('CORE_PROF', 'GE') AND f.degree_tier = 'BS'"
        );
        $facStmt->execute([$applicationId]);
        if ((int) $facStmt->fetchColumn() > 0) {
            $deficiencies[] = ['code' => 'GR_FACULTY_100_MASTERS', 'message' => 'GR requires 100% Master’s-qualified faculty for core and GE courses.'];
        }

        $chkStmt = $this->pdo->prepare('SELECT * FROM gr_conversion_checklists WHERE application_id = ?');
        $chkStmt->execute([$applicationId]);
        $chk = $chkStmt->fetch();
        if (!is_array($chk)
            || ((int) $chk['capstone_outputs_verified']) !== 1
            || ((int) $chk['defense_panel_records_verified']) !== 1
            || ((int) $chk['notarized_ojt_moas_verified']) !== 1
            || ((int) $chk['audited_fs_3yr_verified']) !== 1
            || ((int) $chk['stakeholder_fee_consultation_verified']) !== 1
        ) {
            $deficiencies[] = ['code' => 'GR_CHECKLIST_INCOMPLETE', 'message' => 'GR checklist requires Capstone/Defense records, notarized OJT MOAs, 3-yr AFS, and stakeholder fee consultation.'];
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function addCqiLoopRecord(int $applicationId, array $input): int
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO cqi_loop_records
             (application_id, academic_year, po_code, target_pct, attained_pct, action_taken,
              remeasurement_pct, committee_minutes_ref, research_budget_pct, graduate_employment_rate_pct, employer_satisfaction_score)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $applicationId,
            trim((string) ($input['academic_year'] ?? '')),
            strtoupper(trim((string) ($input['po_code'] ?? ''))),
            (float) ($input['target_pct'] ?? 75.0),
            (float) ($input['attained_pct'] ?? 0.0),
            trim((string) ($input['action_taken'] ?? '')),
            isset($input['remeasurement_pct']) && $input['remeasurement_pct'] !== '' ? (float) $input['remeasurement_pct'] : null,
            trim((string) ($input['committee_minutes_ref'] ?? '')),
            (float) ($input['research_budget_pct'] ?? 0.0),
            (float) ($input['graduate_employment_rate_pct'] ?? 0.0),
            (float) ($input['employer_satisfaction_score'] ?? 0.0),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, message: string}>}
     */
    public function evaluateCqiLoop(int $applicationId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM cqi_loop_records WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $rows = $stmt->fetchAll();

        $deficiencies = [];
        if ($rows === []) {
            $deficiencies[] = ['code' => 'CQI_EMPTY', 'message' => 'No CQI closing-the-loop records logged.'];
            return ['passed' => false, 'deficiencies' => $deficiencies];
        }

        foreach ($rows as $r) {
            if ((float) $r['attained_pct'] < (float) $r['target_pct']
                && (trim((string) $r['action_taken']) === '' || trim((string) $r['committee_minutes_ref']) === '')
            ) {
                $deficiencies[] = ['code' => 'CQI_UNCLOSED_LOOP', 'message' => "PO {$r['po_code']} below target without CQI action & minutes."];
            }
            if ((float) $r['research_budget_pct'] < 2.0) {
                $deficiencies[] = ['code' => 'CQI_RESEARCH_BUDGET', 'message' => 'Research budget utilization below 2% minimum.'];
            }
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
        ];
    }
}
