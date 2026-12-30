<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\GrRoadmapService;
use App\Domain\LeadershipFacultyService;
use App\Domain\LibraryLabCalculatorService;

return [
    'GrRoadmapTest::testPreIssuanceAnnualRolloutGrGateAndCqiLoop' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');

        $pdo->exec("INSERT INTO institution_profile (institution_code, institution_name, short_name, sec_reg_no) VALUES ('ACTS', 'ACTS College', 'ACTS', 'SEC-001')");
        $instId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO institutes (code, name) VALUES ('IICT', 'Institute of Information and Computing Technology')");
        $instituteId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSEMC', 'BSEMC', 'CMO No. 02, s. 2014', 'GP', 'DRAFT')");
        $appId = (int) $pdo->lastInsertId();

        $svc = new GrRoadmapService($pdo);

        // 1. Pre-Issuance conversion gate: PENDING commitment blocks, CONVERTED with refs passes
        $convId = $svc->upsertPreIssuanceConversion($appId, [
            'full_name' => 'Prof. Marco Reyes',
            'role_label' => 'Program Chair',
            'commitment_ref' => 'LOC-2026-01',
            'status' => 'PENDING',
        ]);
        TestAssert::assertFalse($svc->evaluatePreIssuanceGate($appId)['passed']);

        $svc->upsertPreIssuanceConversion($appId, [
            'conversion_id' => $convId,
            'full_name' => 'Prof. Marco Reyes',
            'role_label' => 'Program Chair',
            'commitment_ref' => 'LOC-2026-01',
            'notarized_contract_ref' => 'CONTRACT-2026-01',
            'resignation_clearance_ref' => 'RESIGN-2026-01',
            'file_201_ref' => '201-MR-001',
            'payroll_plantilla_ref' => 'PLANTILLA-2026-05',
            'status' => 'CONVERTED',
        ]);
        TestAssert::assertTrue($svc->evaluatePreIssuanceGate($appId)['passed']);

        // 2. Annual Rollout Milestones
        $svc->upsertAnnualMilestone($appId, [
            'academic_year' => '2026-2027',
            'year_level' => 2,
            'equipment_serial_verified' => 0,
            'student_accident_insurance_active' => 0,
            'faculty_masters_milestone_met' => 0,
        ]);
        TestAssert::assertFalse($svc->evaluateAnnualRollout($appId)['passed']);

        $svc->upsertAnnualMilestone($appId, [
            'academic_year' => '2026-2027',
            'year_level' => 2,
            'equipment_serial_verified' => 1,
            'equipment_serial_numbers' => 'SN-GPU-001..040',
            'library_titles_added' => 700,
            'faculty_masters_milestone_met' => 1,
            'student_accident_insurance_active' => 1,
            'renewal_window_date' => '2027-03-01',
            'status' => 'COMPLIED',
        ]);
        TestAssert::assertTrue($svc->evaluateAnnualRollout($appId)['passed']);

        // 3. GR Conversion Readiness Gate: GP-level resources (3,000 titles, uncommissioned GPU, BS-only faculty) must FAIL GR gate
        $libLab = new LibraryLabCalculatorService($pdo);
        $libLab->upsertLibrary($appId, ['student_population' => 500, 'titles_count' => 3000]);
        $libLab->upsertLab($appId, ['student_population' => 500, 'total_workstations' => 100, 'gpu_po_signed' => 1, 'gpu_physically_commissioned' => 0]);
        $facSvc = new LeadershipFacultyService($pdo);
        $bsFac = $facSvc->upsertFaculty(['faculty_code' => 'F-BS', 'full_name' => 'BS Only', 'employment_type' => 'FT', 'degree_tier' => 'BS']);
        $facSvc->addAssignment($appId, $bsFac, 'EMC101', 'Y1S1', 3.0, 3.0, 'EMC101', 'CORE_PROF');

        $grBad = $svc->evaluateGrConversionReadiness($appId);
        TestAssert::assertFalse($grBad['passed']);
        $grCodes = implode(' | ', array_column($grBad['deficiencies'], 'code'));
        TestAssert::assertContains('GR_LIBRARY_5000', $grCodes);
        TestAssert::assertContains('GR_GPU_COMMISSIONED', $grCodes);
        TestAssert::assertContains('GR_FACULTY_100_MASTERS', $grCodes);
        TestAssert::assertContains('GR_CHECKLIST_INCOMPLETE', $grCodes);

        // Upgrade to full GR compliance
        $libLab->upsertLibrary($appId, ['student_population' => 500, 'titles_count' => 5200]);
        $libLab->upsertLab($appId, ['student_population' => 500, 'total_workstations' => 100, 'gpu_physically_commissioned' => 1]);
        $facSvc->upsertFaculty(['faculty_code' => 'F-BS', 'full_name' => 'Now Masters', 'employment_type' => 'FT', 'degree_tier' => 'MASTERS']);
        $svc->upsertGrChecklist($appId, [
            'capstone_outputs_verified' => 1,
            'defense_panel_records_verified' => 1,
            'notarized_ojt_moas_verified' => 1,
            'audited_fs_3yr_verified' => 1,
            'stakeholder_fee_consultation_verified' => 1,
        ]);
        $grOk = $svc->evaluateGrConversionReadiness($appId);
        TestAssert::assertTrue($grOk['passed'], json_encode($grOk['deficiencies']));

        // 4. CQI Closing-the-Loop & 2-5% research budget
        $svc->addCqiLoopRecord($appId, [
            'academic_year' => '2026-2027',
            'po_code' => 'PO-01',
            'target_pct' => 80.0,
            'attained_pct' => 72.0,
            'action_taken' => 'Added laboratory remedial workshops',
            'remeasurement_pct' => 84.0,
            'committee_minutes_ref' => 'CQI-MIN-2027-01',
            'research_budget_pct' => 3.5,
            'graduate_employment_rate_pct' => 88.0,
            'employer_satisfaction_score' => 4.6,
        ]);
        TestAssert::assertTrue($svc->evaluateCqiLoop($appId)['passed']);
    },
];
