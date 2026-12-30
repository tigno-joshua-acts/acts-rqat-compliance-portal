<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\LeadershipFacultyService;

return [
    'LeadershipFacultyTest::testLeadershipRecencyPreIssuanceAndFacultyQuorumShares' => static function (): void {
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

        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
        $bscsId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSIS', 'BSIS', 'CMO No. 25, s. 2015', 'PRE_ISSUANCE', 'DRAFT')");
        $bsisPreId = (int) $pdo->lastInsertId();

        $svc = new LeadershipFacultyService($pdo);

        // GP-stage BSCS: Dean (10/12 doctorate) + Chair (3/5 masters) with Letter of Commitment -> PASS
        $svc->upsertLeadership($bscsId, [
            'role' => 'DEAN',
            'full_name' => 'Dr. Elena Santos',
            'highest_degree' => 'PhD CS',
            'so_cav_verified' => 1,
            'prc_required' => 0,
            'non_ft_elsewhere_cleared' => 1,
            'name_spelling_consistent' => 1,
            'recency_route' => 'ALLIED_DOCTORATE_10_IN_12',
            'relevant_years_in_window' => 10,
            'letter_of_commitment_filed' => 1,
        ]);
        $svc->upsertLeadership($bscsId, [
            'role' => 'PROGRAM_CHAIR',
            'full_name' => 'Prof. Marco Reyes',
            'highest_degree' => 'MSCS',
            'so_cav_verified' => 1,
            'prc_required' => 0,
            'non_ft_elsewhere_cleared' => 1,
            'name_spelling_consistent' => 1,
            'recency_route' => 'MASTERS_3_IN_5',
            'relevant_years_in_window' => 4,
            'letter_of_commitment_filed' => 1,
        ]);

        // PRE_ISSUANCE BSIS: Chair has 2/5 recency AND missing notarized contract + resignation -> blocked
        $svc->upsertLeadership($bsisPreId, [
            'role' => 'DEAN',
            'full_name' => 'Dr. Elena Santos',
            'highest_degree' => 'PhD CS',
            'so_cav_verified' => 1,
            'non_ft_elsewhere_cleared' => 1,
            'name_spelling_consistent' => 1,
            'recency_route' => 'ALLIED_DOCTORATE_10_IN_12',
            'relevant_years_in_window' => 10,
            'letter_of_commitment_filed' => 1,
            'notarized_contract_filed' => 1,
            'prior_resignation_filed' => 1,
        ]);
        $svc->upsertLeadership($bsisPreId, [
            'role' => 'PROGRAM_CHAIR',
            'full_name' => 'Prof. Juan Dela Cruz',
            'highest_degree' => 'MIT',
            'so_cav_verified' => 1,
            'non_ft_elsewhere_cleared' => 1,
            'name_spelling_consistent' => 1,
            'recency_route' => 'MASTERS_3_IN_5',
            'relevant_years_in_window' => 2,
            'letter_of_commitment_filed' => 1,
            'notarized_contract_filed' => 0,
            'prior_resignation_filed' => 0,
        ]);

        $bsisLeadEval = $svc->evaluateLeadership($bsisPreId);
        TestAssert::assertFalse($bsisLeadEval['passed']);
        TestAssert::assertTrue($bsisLeadEval['pre_issuance_blocked']);
        $leadCodes = implode(' | ', array_column($bsisLeadEval['deficiencies'], 'code'));
        TestAssert::assertContains('LEAD_RECENCY_FAILED', $leadCodes);
        TestAssert::assertContains('LEAD_PRE_ISSUANCE_GATE', $leadCodes);

        // 3 dedicated FT faculty for BSCS (1 MSCS + 2 CS Masters/BS, >=40% FT, >=60% CS, >=30% FT MSCS)
        $f1 = $svc->upsertFaculty([
            'faculty_code' => 'FAC-01',
            'full_name' => 'Prof. MSCS One',
            'employment_type' => 'FT',
            'degree_tier' => 'MSCS',
            'is_cs_degree' => 1,
            'quorum_home_application_id' => $bscsId,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'MON,WED',
        ]);
        $f2 = $svc->upsertFaculty([
            'faculty_code' => 'FAC-02',
            'full_name' => 'Prof. CS Two',
            'employment_type' => 'FT',
            'degree_tier' => 'MASTERS',
            'is_cs_degree' => 1,
            'quorum_home_application_id' => $bscsId,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'TUE,THU',
        ]);
        $f3 = $svc->upsertFaculty([
            'faculty_code' => 'FAC-03',
            'full_name' => 'Prof. CS Three',
            'employment_type' => 'FT',
            'degree_tier' => 'MASTERS',
            'is_cs_degree' => 1,
            'quorum_home_application_id' => $bscsId,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'MON,FRI',
        ]);
        $fGe = $svc->upsertFaculty([
            'faculty_code' => 'FAC-GE1',
            'full_name' => 'Prof. GE Masters',
            'employment_type' => 'FT',
            'degree_tier' => 'MASTERS',
            'is_ge_faculty' => 1,
            'fixed_ft_pay' => 1,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'MON,WED',
        ]);
        $fPe = $svc->upsertFaculty([
            'faculty_code' => 'FAC-PE1',
            'full_name' => 'Prof. PE Instructor',
            'employment_type' => 'FT',
            'degree_tier' => 'MASTERS',
            'is_pe_faculty' => 1,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'TUE,THU',
        ]);

        // Attempt to double-count FAC-01 as quorum home for BSIS -> must throw!
        TestAssert::assertThrows(
            InvalidArgumentException::class,
            static fn () => $svc->upsertFaculty([
                'faculty_code' => 'FAC-01',
                'full_name' => 'Prof. MSCS One',
                'employment_type' => 'FT',
                'degree_tier' => 'MSCS',
                'is_cs_degree' => 1,
                'quorum_home_application_id' => $bsisPreId,
            ]),
            'quorum'
        );

        $svc->addAssignment($bscsId, $f1, 'CC101', 'Y1S1', 3.0, 5.0, 'CC101', 'CORE_PROF');
        $svc->addAssignment($bscsId, $f2, 'CC102', 'Y1S2', 3.0, 5.0, 'CC102', 'CORE_PROF');
        $svc->addAssignment($bscsId, $f3, 'CS201', 'Y2S1', 3.0, 3.0, 'CS201', 'CORE_PROF');
        $svc->addAssignment($bscsId, $fGe, 'GE101', 'Y1S1', 3.0, 3.0, 'GE101', 'GE');
        $svc->addAssignment($bscsId, $fPe, 'PE1', 'Y1S1', 2.0, 2.0, 'PE1', 'PE');

        $facEval = $svc->evaluateFacultyQuorumAndShares($bscsId);
        TestAssert::assertTrue($facEval['passed'], json_encode($facEval['deficiencies']));
        TestAssert::assertSame(3, $facEval['metrics']['dedicated_ft_count']);
        TestAssert::assertSame(100.0, $facEval['metrics']['ft_core_share_pct']);
        TestAssert::assertSame(100.0, $facEval['metrics']['cs_degree_share_pct']);
    },
];
