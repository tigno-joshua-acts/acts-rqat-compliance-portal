<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class LeadershipFacultyService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertLeadership(int $applicationId, array $input): void
    {
        $role = strtoupper(trim((string) ($input['role'] ?? '')));
        $name = trim((string) ($input['full_name'] ?? ''));
        $route = strtoupper(trim((string) ($input['recency_route'] ?? 'MASTERS_3_IN_5')));
        if (!in_array($role, ['DEAN', 'PROGRAM_CHAIR'], true) || $name === '') {
            throw new InvalidArgumentException('Valid leadership role (DEAN/PROGRAM_CHAIR) and full name are required.');
        }
        if (!in_array($route, ['MASTERS_3_IN_5', 'ALLIED_DOCTORATE_10_IN_12'], true)) {
            throw new InvalidArgumentException('Invalid recency route.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO program_leadership
             (application_id, role, full_name, highest_degree, so_cav_verified, prc_required, prc_license_no,
              non_ft_elsewhere_cleared, name_spelling_consistent, recency_route, relevant_years_in_window,
              letter_of_commitment_filed, notarized_contract_filed, prior_resignation_filed)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                full_name = VALUES(full_name),
                highest_degree = VALUES(highest_degree),
                so_cav_verified = VALUES(so_cav_verified),
                prc_required = VALUES(prc_required),
                prc_license_no = VALUES(prc_license_no),
                non_ft_elsewhere_cleared = VALUES(non_ft_elsewhere_cleared),
                name_spelling_consistent = VALUES(name_spelling_consistent),
                recency_route = VALUES(recency_route),
                relevant_years_in_window = VALUES(relevant_years_in_window),
                letter_of_commitment_filed = VALUES(letter_of_commitment_filed),
                notarized_contract_filed = VALUES(notarized_contract_filed),
                prior_resignation_filed = VALUES(prior_resignation_filed)'
        );
        $stmt->execute([
            $applicationId,
            $role,
            $name,
            trim((string) ($input['highest_degree'] ?? '')),
            !empty($input['so_cav_verified']) ? 1 : 0,
            !empty($input['prc_required']) ? 1 : 0,
            trim((string) ($input['prc_license_no'] ?? '')),
            !empty($input['non_ft_elsewhere_cleared']) ? 1 : 0,
            isset($input['name_spelling_consistent']) ? (!empty($input['name_spelling_consistent']) ? 1 : 0) : 1,
            $route,
            max(0, (int) ($input['relevant_years_in_window'] ?? 0)),
            !empty($input['letter_of_commitment_filed']) ? 1 : 0,
            !empty($input['notarized_contract_filed']) ? 1 : 0,
            !empty($input['prior_resignation_filed']) ? 1 : 0,
        ]);
    }

    /**
     * @return array{passed: bool, pre_issuance_blocked: bool, deficiencies: list<array{code: string, message: string}>}
     */
    public function evaluateLeadership(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT stage FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $stage = strtoupper((string) ($appStmt->fetchColumn() ?: 'GP'));

        $stmt = $this->pdo->prepare('SELECT * FROM program_leadership WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $rows = $stmt->fetchAll();

        $byRole = [];
        foreach ($rows as $r) {
            $byRole[(string) $r['role']] = $r;
        }

        $deficiencies = [];
        $preIssuanceBlocked = false;

        foreach (['DEAN', 'PROGRAM_CHAIR'] as $reqRole) {
            if (!isset($byRole[$reqRole])) {
                $deficiencies[] = ['code' => 'LEAD_MISSING_' . $reqRole, 'message' => "$reqRole record is missing."];
                continue;
            }
            $r = $byRole[$reqRole];
            if (((int) $r['so_cav_verified']) !== 1) {
                $deficiencies[] = ['code' => 'LEAD_SO_CAV', 'message' => "$reqRole lacks SO/CAV degree verification."];
            }
            if (((int) $r['prc_required']) === 1 && trim((string) $r['prc_license_no']) === '') {
                $deficiencies[] = ['code' => 'LEAD_PRC_MISSING', 'message' => "$reqRole requires an active PRC license."];
            }
            if (((int) $r['non_ft_elsewhere_cleared']) !== 1) {
                $deficiencies[] = ['code' => 'LEAD_FT_ELSEWHERE', 'message' => "$reqRole lacks non-FT-elsewhere clearance."];
            }
            if (((int) $r['name_spelling_consistent']) !== 1) {
                $deficiencies[] = ['code' => 'LEAD_NAME_MISMATCH', 'message' => "$reqRole name spelling differs across TOR/Diploma/CV."];
            }
            $yrs = (int) $r['relevant_years_in_window'];
            $minYrs = (string) $r['recency_route'] === 'ALLIED_DOCTORATE_10_IN_12' ? 10 : 3;
            if ($yrs < $minYrs) {
                $deficiencies[] = ['code' => 'LEAD_RECENCY_FAILED', 'message' => "$reqRole does not meet {$minYrs}-yr recency requirement."];
            }
            if ($stage === 'GP' && ((int) $r['letter_of_commitment_filed']) !== 1) {
                $deficiencies[] = ['code' => 'LEAD_GP_COMMITMENT', 'message' => "$reqRole requires signed Letter of Commitment at GP."];
            }
            if (in_array($stage, ['PRE_ISSUANCE', 'RENEWAL', 'GR'], true)
                && (((int) $r['notarized_contract_filed']) !== 1 || ((int) $r['prior_resignation_filed']) !== 1)
            ) {
                $preIssuanceBlocked = true;
                $deficiencies[] = [
                    'code' => 'LEAD_PRE_ISSUANCE_GATE',
                    'message' => "$reqRole blocks Permit Issuance until Notarized Contract and Prior-Employer Resignation are filed.",
                ];
            }
        }

        return [
            'passed' => $deficiencies === [],
            'pre_issuance_blocked' => $preIssuanceBlocked,
            'deficiencies' => $deficiencies,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertFaculty(array $input): int
    {
        $code = strtoupper(trim((string) ($input['faculty_code'] ?? '')));
        $name = trim((string) ($input['full_name'] ?? ''));
        $empType = strtoupper(trim((string) ($input['employment_type'] ?? 'FT')));
        $tier = strtoupper(trim((string) ($input['degree_tier'] ?? 'MASTERS')));
        $adminRole = strtoupper(trim((string) ($input['admin_role'] ?? 'NONE')));
        $homeAppId = isset($input['quorum_home_application_id']) && $input['quorum_home_application_id'] !== ''
            ? (int) $input['quorum_home_application_id']
            : null;

        if ($code === '' || $name === '' || !in_array($empType, ['FT', 'PT'], true) || !in_array($tier, ['BS', 'MASTERS', 'MSCS', 'DOCTORATE'], true)) {
            throw new InvalidArgumentException('Valid faculty code, name, employment type, and degree tier are required.');
        }

        // Prevent cross-program FT double-counting
        if ($homeAppId !== null) {
            $chk = $this->pdo->prepare('SELECT quorum_home_application_id FROM faculty_members WHERE faculty_code = ?');
            $chk->execute([$code]);
            $existingHome = $chk->fetchColumn();
            if ($existingHome !== false && $existingHome !== null && (int) $existingHome !== $homeAppId) {
                throw new InvalidArgumentException("Faculty $code is already counted toward dedicated FT quorum of application #$existingHome.");
            }
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO faculty_members
             (faculty_code, full_name, employment_type, degree_tier, degree_field, is_cs_degree, is_ge_faculty,
              is_pe_faculty, fixed_ft_pay, outside_teaching_permit_filed, quorum_home_application_id,
              consultation_hrs_wk, consultation_days, admin_role)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                full_name = VALUES(full_name),
                employment_type = VALUES(employment_type),
                degree_tier = VALUES(degree_tier),
                degree_field = VALUES(degree_field),
                is_cs_degree = VALUES(is_cs_degree),
                is_ge_faculty = VALUES(is_ge_faculty),
                is_pe_faculty = VALUES(is_pe_faculty),
                fixed_ft_pay = VALUES(fixed_ft_pay),
                outside_teaching_permit_filed = VALUES(outside_teaching_permit_filed),
                quorum_home_application_id = VALUES(quorum_home_application_id),
                consultation_hrs_wk = VALUES(consultation_hrs_wk),
                consultation_days = VALUES(consultation_days),
                admin_role = VALUES(admin_role)'
        );
        $stmt->execute([
            $code,
            $name,
            $empType,
            $tier,
            trim((string) ($input['degree_field'] ?? '')),
            !empty($input['is_cs_degree']) ? 1 : 0,
            !empty($input['is_ge_faculty']) ? 1 : 0,
            !empty($input['is_pe_faculty']) ? 1 : 0,
            !empty($input['fixed_ft_pay']) ? 1 : 0,
            !empty($input['outside_teaching_permit_filed']) ? 1 : 0,
            $homeAppId,
            (float) ($input['consultation_hrs_wk'] ?? 0.0),
            strtoupper(trim((string) ($input['consultation_days'] ?? ''))),
            in_array($adminRole, ['NONE', 'DEAN', 'CHAIR'], true) ? $adminRole : 'NONE',
        ]);

        $idStmt = $this->pdo->prepare('SELECT faculty_id FROM faculty_members WHERE faculty_code = ?');
        $idStmt->execute([$code]);
        return (int) $idStmt->fetchColumn();
    }

    public function addAssignment(
        int $applicationId,
        int $facultyId,
        string $courseCode,
        string $termLabel,
        float $units,
        float $contactHrsWk,
        string $prepCode,
        string $category = 'CORE_PROF'
    ): int {
        $cat = strtoupper(trim($category));
        if (!in_array($cat, ['CORE_PROF', 'GE', 'PE'], true)) {
            throw new InvalidArgumentException('Invalid course category.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO faculty_assignments
             (application_id, faculty_id, course_code, term_label, units, contact_hrs_wk, prep_code, course_category)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $applicationId,
            $facultyId,
            strtoupper(trim($courseCode)),
            strtoupper(trim($termLabel)),
            $units,
            $contactHrsWk,
            strtoupper(trim($prepCode)),
            $cat,
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array{
     *   passed: bool,
     *   metrics: array<string, float|int>,
     *   deficiencies: list<array{code: string, message: string}>
     * }
     */
    public function evaluateFacultyQuorumAndShares(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT program_code FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $programCode = strtoupper((string) ($appStmt->fetchColumn() ?: ''));

        $qStmt = $this->pdo->prepare(
            "SELECT faculty_id, degree_tier, is_cs_degree FROM faculty_members
             WHERE quorum_home_application_id = ? AND employment_type = 'FT'"
        );
        $qStmt->execute([$applicationId]);
        $quorumRows = $qStmt->fetchAll();
        $dedicatedFtCount = count($quorumRows);

        $aStmt = $this->pdo->prepare(
            'SELECT a.units, a.course_category, f.faculty_id, f.employment_type, f.degree_tier,
                    f.is_cs_degree, f.is_ge_faculty, f.is_pe_faculty, f.fixed_ft_pay
             FROM faculty_assignments a
             JOIN faculty_members f ON f.faculty_id = a.faculty_id
             WHERE a.application_id = ?'
        );
        $aStmt->execute([$applicationId]);
        $assignments = $aStmt->fetchAll();

        $coreTotalUnits = 0.0;
        $coreFtUnits = 0.0;
        $coreCsUnits = 0.0;
        $geNonMasters = false;
        $peNonQualified = false;
        $ftMscsCount = 0;

        foreach ($quorumRows as $qr) {
            if ((string) $qr['degree_tier'] === 'MSCS') {
                $ftMscsCount++;
            }
        }

        foreach ($assignments as $a) {
            $units = (float) $a['units'];
            $cat = (string) $a['course_category'];
            if ($cat === 'CORE_PROF') {
                $coreTotalUnits += $units;
                if ((string) $a['employment_type'] === 'FT') {
                    $coreFtUnits += $units;
                }
                if (((int) $a['is_cs_degree']) === 1) {
                    $coreCsUnits += $units;
                }
            } elseif ($cat === 'GE') {
                if (!in_array((string) $a['degree_tier'], ['MASTERS', 'MSCS', 'DOCTORATE'], true)) {
                    $geNonMasters = true;
                }
            } elseif ($cat === 'PE') {
                if (((int) $a['is_pe_faculty']) !== 1) {
                    $peNonQualified = true;
                }
            }
        }

        $ftSharePct = $coreTotalUnits > 0.0 ? round(($coreFtUnits / $coreTotalUnits) * 100.0, 2) : 0.0;
        $csSharePct = $coreTotalUnits > 0.0 ? round(($coreCsUnits / $coreTotalUnits) * 100.0, 2) : 0.0;
        $ftMscsSharePct = $dedicatedFtCount > 0 ? round(($ftMscsCount / $dedicatedFtCount) * 100.0, 2) : 0.0;

        $deficiencies = [];
        if ($dedicatedFtCount < 3) {
            $deficiencies[] = ['code' => 'FAC_QUORUM_MIN3', 'message' => 'Program requires at least 3 dedicated FT faculty members.'];
        }
        if ($ftSharePct < 40.0) {
            $deficiencies[] = ['code' => 'FAC_FT_SHARE_40', 'message' => 'FT faculty must teach at least 40% of core/professional units.'];
        }
        if ($programCode === 'BSCS') {
            if ($csSharePct < 60.0) {
                $deficiencies[] = ['code' => 'FAC_BSCS_60_CS', 'message' => 'BSCS requires >= 60% of core/prof units taught by CS degree holders.'];
            }
            if ($ftMscsSharePct < 30.0) {
                $deficiencies[] = ['code' => 'FAC_BSCS_30_MSCS', 'message' => 'BSCS requires >= 30% of FT faculty to hold MSCS degrees.'];
            }
        }
        if ($geNonMasters) {
            $deficiencies[] = ['code' => 'FAC_GE_MASTERS', 'message' => 'GE Matrix requires 100% Master’s degree holders in specialization.'];
        }
        if ($peNonQualified) {
            $deficiencies[] = ['code' => 'FAC_PE_QUAL', 'message' => 'PE courses must be taught by PE-qualified instructors.'];
        }

        return [
            'passed' => $deficiencies === [],
            'metrics' => [
                'dedicated_ft_count' => $dedicatedFtCount,
                'ft_core_share_pct' => $ftSharePct,
                'cs_degree_share_pct' => $csSharePct,
                'ft_mscs_share_pct' => $ftMscsSharePct,
            ],
            'deficiencies' => $deficiencies,
        ];
    }
}
