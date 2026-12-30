<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\LeadershipFacultyService;
use App\Domain\LoadInventoryService;

return [
    'LoadInventoryTest::testDualLoadCapsConsultationPermitsAndPcRatio' => static function (): void {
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
        $appId = (int) $pdo->lastInsertId();

        $facSvc = new LeadershipFacultyService($pdo);
        // Lab-heavy FT faculty: 21 units / 35 contact hrs (>30h & >6h overload), 5 preps, weekend-only consultation
        $badFt = $facSvc->upsertFaculty([
            'faculty_code' => 'F-LAB',
            'full_name' => 'Prof. Overloaded',
            'employment_type' => 'FT',
            'degree_tier' => 'MSCS',
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'SAT,SUN',
        ]);
        for ($i = 1; $i <= 5; $i++) {
            $facSvc->addAssignment($appId, $badFt, 'CS10' . $i, 'Y1S1', $i === 5 ? 5.0 : 4.0, 7.0, 'PREP' . $i, 'CORE_PROF');
        }

        // Dean exceeding 9h cap + PT without outside-teaching permit
        $badDean = $facSvc->upsertFaculty([
            'faculty_code' => 'F-DEAN',
            'full_name' => 'Dean Heavy',
            'employment_type' => 'FT',
            'degree_tier' => 'DOCTORATE',
            'admin_role' => 'DEAN',
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'MON,WED',
        ]);
        $facSvc->addAssignment($appId, $badDean, 'CS301', 'Y3S1', 6.0, 12.0, 'CS301', 'CORE_PROF');

        $badPt = $facSvc->upsertFaculty([
            'faculty_code' => 'F-PT',
            'full_name' => 'Prof. PartTime',
            'employment_type' => 'PT',
            'degree_tier' => 'MASTERS',
            'outside_teaching_permit_filed' => 0,
            'consultation_hrs_wk' => 4.0,
            'consultation_days' => 'TUE,THU',
        ]);
        $facSvc->addAssignment($appId, $badPt, 'GE101', 'Y1S1', 3.0, 3.0, 'GE101', 'GE');

        $loadSvc = new LoadInventoryService($pdo);
        // 9 FTE faculty + 2 admins requires ceil(9/3) + 2 = 5 PCs; providing 4 fails
        $loadSvc->upsertPcInventory($appId, 4, 9, 2);

        $eval = $loadSvc->evaluateLoadsAndInventory($appId);
        TestAssert::assertFalse($eval['passed']);
        $codes = implode(' | ', array_column($eval['deficiencies'], 'code'));
        TestAssert::assertContains('LOAD_CONTACT_OVER_30H', $codes);
        TestAssert::assertContains('LOAD_PREPS_OVER_4', $codes);
        TestAssert::assertContains('LOAD_OVERLOAD_OVER_6H', $codes);
        TestAssert::assertContains('LOAD_WEEKEND_CONSULTATION', $codes);
        TestAssert::assertContains('LOAD_DEAN_OVER_9H', $codes);
        TestAssert::assertContains('LOAD_PT_OUTSIDE_PERMIT', $codes);
        TestAssert::assertContains('FACILITY_PC_DEFICIT', $codes);

        // Fix PC inventory to 5 -> FACILITY_PC_DEFICIT clears
        $loadSvc->upsertPcInventory($appId, 5, 9, 2);
        $eval2 = $loadSvc->evaluateLoadsAndInventory($appId);
        $codes2 = implode(' | ', array_column($eval2['deficiencies'], 'code'));
        TestAssert::assertFalse(str_contains($codes2, 'FACILITY_PC_DEFICIT'));
    },
];
