<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\LibraryLabCalculatorService;

return [
    'LibraryLabCalculatorTest::testCmo22LibraryAndGpuLabCalculators' => static function (): void {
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
        $bsemcGpId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSEMC', 'BSEMC', 'CMO No. 02, s. 2014', 'GR', 'DRAFT')");
        $bsemcGrId = (int) $pdo->lastInsertId();

        $svc = new LibraryLabCalculatorService($pdo);

        // GP BSEMC: 3,000 titles, 10% Filipiniana, 20% 5-yr currency, 5 books/course, 3 journals, 50 periodicals,
        // 500 students -> 5% seating = 25 (passes statutory, triggers QA_ADVISORY for <15%=75), 1 FT lib + 1 FT staff
        $svc->upsertLibrary($bsemcGpId, [
            'student_population' => 500,
            'titles_count' => 3000,
            'filipiniana_titles' => 300,
            'last_5yr_titles' => 600,
            'prof_courses_count' => 20,
            'books_per_prof_course_min' => 5,
            'journals_count' => 3,
            'periodicals_count' => 50,
            'seating_capacity' => 25,
            'ft_librarians' => 1,
            'ft_library_staff' => 1,
            'e_db_active' => 1,
            'collection_policy_5pt' => 1,
            'consortia_moa_notarized' => 1,
        ]);
        // GP lab: 100 workstations (1:5 for 500), 40 in largest class (1:1), 4 Mbps (passes statutory, triggers QA_ADVISORY <50 Mbps),
        // GPU via signed PO + delivery schedule + Notarized Undertaking
        $svc->upsertLab($bsemcGpId, [
            'student_population' => 500,
            'total_workstations' => 100,
            'largest_lab_class_size' => 40,
            'lab_room_workstations' => 40,
            'bandwidth_mbps' => 4.0,
            'bsemc_gpu_compliant' => 1,
            'gpu_po_signed' => 1,
            'gpu_delivery_scheduled' => 1,
            'gpu_undertaking_notarized' => 1,
            'gpu_physically_commissioned' => 0,
        ]);

        $gpLib = $svc->evaluateLibrary($bsemcGpId);
        TestAssert::assertTrue($gpLib['passed'], json_encode($gpLib['deficiencies']));
        TestAssert::assertSame(1, count($gpLib['advisories']));

        $gpLab = $svc->evaluateLab($bsemcGpId);
        TestAssert::assertTrue($gpLab['passed'], json_encode($gpLab['deficiencies']));
        TestAssert::assertSame(1, count($gpLab['advisories']));

        // GR BSEMC: 2,500 students requires 1+1 = 2 librarians & 1+3 = 4 staff; 4,000 titles < 5,000 GR floor;
        // GPU PO-only (not physically commissioned) must fail at GR!
        $svc->upsertLibrary($bsemcGrId, [
            'student_population' => 2500,
            'titles_count' => 4000,
            'filipiniana_titles' => 200,
            'last_5yr_titles' => 500,
            'prof_courses_count' => 20,
            'books_per_prof_course_min' => 3,
            'journals_count' => 2,
            'periodicals_count' => 30,
            'seating_capacity' => 100,
            'ft_librarians' => 1,
            'ft_library_staff' => 2,
            'e_db_active' => 0,
            'collection_policy_5pt' => 0,
            'consortia_moa_notarized' => 0,
        ]);
        $svc->upsertLab($bsemcGrId, [
            'student_population' => 500,
            'total_workstations' => 80,
            'largest_lab_class_size' => 40,
            'lab_room_workstations' => 30,
            'bandwidth_mbps' => 2.0,
            'bsemc_gpu_compliant' => 1,
            'gpu_po_signed' => 1,
            'gpu_delivery_scheduled' => 1,
            'gpu_undertaking_notarized' => 1,
            'gpu_physically_commissioned' => 0,
        ]);

        $grLib = $svc->evaluateLibrary($bsemcGrId);
        TestAssert::assertFalse($grLib['passed']);
        $libCodes = implode(' | ', array_column($grLib['deficiencies'], 'code'));
        TestAssert::assertContains('LIB_TITLES_MIN', $libCodes);
        TestAssert::assertContains('LIB_STAFFING_TIER', $libCodes);
        TestAssert::assertContains('LIB_SEATING_5PCT', $libCodes);

        $grLab = $svc->evaluateLab($bsemcGrId);
        TestAssert::assertFalse($grLab['passed']);
        $labCodes = implode(' | ', array_column($grLab['deficiencies'], 'code'));
        TestAssert::assertContains('LAB_WORKSTATION_1_5', $labCodes);
        TestAssert::assertContains('LAB_CLASS_1_1', $labCodes);
        TestAssert::assertContains('LAB_BANDWIDTH_FLOOR', $labCodes);
        TestAssert::assertContains('LAB_BSEMC_GPU_COMMISSIONING', $labCodes);
    },
];
