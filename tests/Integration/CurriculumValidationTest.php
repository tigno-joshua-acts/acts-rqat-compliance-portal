<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\CurriculumService;
use App\Domain\PsgCatalogService;

return [
    'CurriculumValidationTest::testComparativeCurriculumAndPsgRules' => static function (): void {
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
        $repeat = Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        TestAssert::assertSame([], $repeat, 'Repeat migration must apply 0 files');

        $psgSvc = new PsgCatalogService($pdo);
        $psgSvc->seedFromJson('c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json');

        $pdo->exec("INSERT INTO institution_profile (institution_code, institution_name, short_name, sec_reg_no) VALUES ('ACTS', 'ACTS College', 'ACTS', 'SEC-001')");
        $instId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO institutes (code, name) VALUES ('IICT', 'Institute of Information and Computing Technology')");
        $instituteId = (int) $pdo->lastInsertId();

        $pdo->exec(
            "INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status)
             VALUES ($instId, $instituteId, 'BSCS', 'Bachelor of Science in Computer Science', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')"
        );
        $bscsAppId = (int) $pdo->lastInsertId();

        $pdo->exec(
            "INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status)
             VALUES ($instId, $instituteId, 'BSIS', 'Bachelor of Science in Information Systems', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')"
        );
        $bsisAppId = (int) $pdo->lastInsertId();

        $pdo->exec(
            "INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status)
             VALUES ($instId, $instituteId, 'BSEMC', 'Bachelor of Science in Entertainment and Multimedia Computing', 'CMO No. 02, s. 2014', 'GP', 'DRAFT')"
        );
        $bsemcAppId = (int) $pdo->lastInsertId();

        $svc = new CurriculumService($pdo);

        // Build a complete, compliant BSCS prospectus + institutional STP 1-8 courses
        $bscsCourses = [
            [1, '1', 'GE101', 'Understanding the Self', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'GE102', 'Readings in Philippine History', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'GE103', 'The Contemporary World', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'GE104', 'Mathematics in the Modern World', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '2', 'GE105', 'Purposive Communication', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '2', 'GE106', 'Art Appreciation', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '2', 'GE107', 'Science, Technology and Society', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '2', 'GE108', 'Ethics', 'GE_CORE', 3.0, 0.0, 3.0, null, null, '', ''],
            [2, '1', 'GEE1', 'Living in the IT Era', 'GE_ELECTIVE', 3.0, 0.0, 3.0, null, null, '', ''],
            [2, '1', 'GEE2', 'People and the Earths Ecosystems', 'GE_ELECTIVE', 3.0, 0.0, 3.0, null, null, '', ''],
            [2, '2', 'GEE3', 'Philippine Popular Culture', 'GE_ELECTIVE', 3.0, 0.0, 3.0, null, null, '', ''],
            [2, '2', 'RIZAL', 'Life and Works of Rizal', 'GE_RIZAL', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'PE1', 'PATHFIT 1 Movement Competency', 'PE_PATHFIT', 2.0, 0.0, 2.0, null, null, '', ''],
            [1, '2', 'PE2', 'PATHFIT 2 Exercise-based Fitness', 'PE_PATHFIT', 2.0, 0.0, 2.0, null, null, 'PE1', ''],
            [2, '1', 'PE3', 'PATHFIT 3 Dance and Sports', 'PE_PATHFIT', 2.0, 0.0, 2.0, null, null, 'PE2', ''],
            [2, '2', 'PE4', 'PATHFIT 4 Team Sports', 'PE_PATHFIT', 2.0, 0.0, 2.0, null, null, 'PE3', ''],
            [1, '1', 'NSTP1', 'NSTP 1 Civic Welfare Training', 'NSTP', 3.0, 0.0, 3.0, 'CWTS', null, '', ''],
            [1, '2', 'NSTP2', 'NSTP 2 Civic Welfare Training', 'NSTP', 3.0, 0.0, 3.0, 'CWTS', null, 'NSTP1', ''],
            [2, '1', 'PEACE1', 'Peace and Indigenous Peoples Studies', 'PEACE_IP', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'MATH1', 'Discrete Structures 1', 'ADDITIONAL_MATH', 3.0, 0.0, 3.0, null, null, '', ''],
            [1, '1', 'CC101', 'Introduction to Computing', 'PSG_CORE', 2.0, 1.0, 5.0, null, null, '', ''],
            [1, '2', 'CC102', 'Computer Programming 1', 'PSG_CORE', 2.0, 1.0, 5.0, null, null, 'CC101', ''],
            [2, '1', 'CC103', 'Data Structures and Algorithms', 'PSG_CORE', 2.0, 1.0, 5.0, null, null, 'CC102', ''],
            [2, '2', 'CS201', 'Algorithms and Complexity', 'PSG_CORE', 3.0, 0.0, 3.0, null, null, 'CC103', ''],
            [3, '1', 'CSE1', 'CS Elective 1 Theory of Computation', 'PSG_ELECTIVE', 3.0, 0.0, 3.0, null, null, 'CS201', ''],
            [3, '1', 'CSE2', 'CS Elective 2 Compiler Design', 'PSG_ELECTIVE', 3.0, 0.0, 3.0, null, null, 'CS201', ''],
            [3, '2', 'CSE3', 'CS Elective 3 Machine Learning Algorithms', 'PSG_ELECTIVE', 3.0, 0.0, 3.0, null, null, 'CS201', ''],
            [4, '1', 'THESIS1', 'CS Thesis Writing 1', 'THESIS_CAPSTONE', 3.0, 0.0, 3.0, null, null, 'CSE1', ''],
            [4, '2', 'OJT1', 'Practicum / OJT (300 hrs)', 'OJT_PRACTICUM', 3.0, 0.0, 3.0, null, null, 'THESIS1', ''],
            // Institutional courses must NOT inflate CHED-required totals
            [1, '1', 'STP1', 'Student Formation Program 1', 'INSTITUTIONAL', 2.0, 0.0, 2.0, null, null, '', ''],
            [1, '2', 'STP2', 'Student Formation Program 2', 'INSTITUTIONAL', 2.0, 0.0, 2.0, null, null, '', ''],
        ];

        foreach ($bscsCourses as $c) {
            $svc->addCourse($bscsAppId, [
                'year_level' => $c[0],
                'semester' => $c[1],
                'course_code' => $c[2],
                'course_title' => $c[3],
                'course_cluster' => $c[4],
                'lec_units' => $c[5],
                'lab_units' => $c[6],
                'scheduled_contact_hours_wk' => $c[7],
                'nstp_component' => $c[8],
                'emc_track' => $c[9],
                'prereq_codes' => $c[10],
                'coreq_codes' => $c[11],
                'is_institutional' => $c[4] === 'INSTITUTIONAL' ? 1 : 0,
            ]);
        }

        $eval = $svc->evaluateCurriculum($bscsAppId);
        TestAssert::assertTrue($eval['passed'], 'Complete BSCS curriculum must pass: ' . json_encode($eval['deficiencies']));
        TestAssert::assertSame(36.0, $eval['totals']['ge_total']);
        TestAssert::assertSame(8.0, $eval['totals']['pe_total']);
        TestAssert::assertSame(6.0, $eval['totals']['nstp_total']);
        TestAssert::assertSame(4.0, $eval['totals']['institutional_total']);
        TestAssert::assertSame(3.0, $eval['totals']['additional_math_total']);

        // BSIS missing 12u IS electives and domain courses + broken prereq
        $svc->addCourse($bsisAppId, [
            'year_level' => 2,
            'semester' => '1',
            'course_code' => 'IS101',
            'course_title' => 'Fundamentals of Information Systems',
            'course_cluster' => 'PSG_CORE',
            'lec_units' => 3.0,
            'lab_units' => 0.0,
            'scheduled_contact_hours_wk' => 3.0,
            'prereq_codes' => 'NONEXISTENT_PREREQ',
        ]);
        $bsisEval = $svc->evaluateCurriculum($bsisAppId);
        TestAssert::assertFalse($bsisEval['passed']);
        $bsisJoined = implode(' | ', array_column($bsisEval['deficiencies'], 'code'));
        TestAssert::assertContains('CURR_BSIS_ELECTIVES', $bsisJoined);
        TestAssert::assertContains('CURR_BSIS_DOMAIN', $bsisJoined);
        TestAssert::assertContains('CURR_PREREQ_CHAIN', $bsisJoined);

        // BSEMC missing GD/DAT track, < 5 core EMC courses, and OJT below 80% threshold
        $svc->addCourse($bsemcAppId, [
            'year_level' => 1,
            'semester' => '1',
            'course_code' => 'EMC101',
            'course_title' => 'Intro to EMC',
            'course_cluster' => 'PSG_CORE',
            'lec_units' => 3.0,
            'lab_units' => 0.0,
            'scheduled_contact_hours_wk' => 3.0,
        ]);
        $svc->addCourse($bsemcAppId, [
            'year_level' => 1,
            'semester' => '2',
            'course_code' => 'OJT_EMC',
            'course_title' => 'EMC Practicum',
            'course_cluster' => 'OJT_PRACTICUM',
            'lec_units' => 3.0,
            'lab_units' => 0.0,
            'scheduled_contact_hours_wk' => 3.0,
        ]);
        $svc->addCourse($bsemcAppId, [
            'year_level' => 2,
            'semester' => '1',
            'course_code' => 'EMC102',
            'course_title' => 'Game Design Fundamentals',
            'course_cluster' => 'PSG_CORE',
            'lec_units' => 3.0,
            'lab_units' => 0.0,
            'scheduled_contact_hours_wk' => 3.0,
        ]);
        $bsemcEval = $svc->evaluateCurriculum($bsemcAppId);
        TestAssert::assertFalse($bsemcEval['passed']);
        $bsemcJoined = implode(' | ', array_column($bsemcEval['deficiencies'], 'code'));
        TestAssert::assertContains('CURR_BSEMC_TRACK', $bsemcJoined);
        TestAssert::assertContains('CURR_BSEMC_CORE', $bsemcJoined);
        TestAssert::assertContains('CURR_OJT_THRESHOLD', $bsemcJoined);
    },
];
