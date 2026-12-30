<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\CurriculumService;
use App\Domain\UtilizationService;

return [
    'ContactHourUtilizationTest::testContactHoursRoomConflictsAndExport' => static function (): void {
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

        $currSvc = new CurriculumService($pdo);
        // PATHFIT encoded as Lab or 3u Lec must be rejected
        TestAssert::assertThrows(
            InvalidArgumentException::class,
            static fn () => $currSvc->addCourse($appId, [
                'year_level' => 1,
                'semester' => '1',
                'course_code' => 'PE_BAD',
                'course_title' => 'PATHFIT Bad Lab',
                'course_cluster' => 'PE_PATHFIT',
                'lec_units' => 1.0,
                'lab_units' => 1.0,
            ]),
            'PATHFIT'
        );
        TestAssert::assertThrows(
            InvalidArgumentException::class,
            static fn () => $currSvc->addCourse($appId, [
                'year_level' => 1,
                'semester' => '1',
                'course_code' => 'PE_BAD3',
                'course_title' => 'PATHFIT Bad 3u',
                'course_cluster' => 'PE_PATHFIT',
                'lec_units' => 3.0,
                'lab_units' => 0.0,
            ]),
            'PATHFIT'
        );

        // 2 Lec + 1 Lab requires 5 hrs/wk (36 + 54 = 90 hrs/sem). Encoding 4 hrs/wk must flag!
        $underCourseId = $currSvc->addCourse($appId, [
            'year_level' => 1,
            'semester' => '1',
            'course_code' => 'CC101',
            'course_title' => 'Intro to Computing',
            'course_cluster' => 'PSG_CORE',
            'lec_units' => 2.0,
            'lab_units' => 1.0,
            'scheduled_contact_hours_wk' => 4.0,
        ]);
        $okCourseId = $currSvc->addCourse($appId, [
            'year_level' => 1,
            'semester' => '2',
            'course_code' => 'CC102',
            'course_title' => 'Programming 1',
            'course_cluster' => 'PSG_CORE',
            'lec_units' => 2.0,
            'lab_units' => 1.0,
            'scheduled_contact_hours_wk' => 5.0,
        ]);

        $utilSvc = new UtilizationService($pdo);
        $contactAudit = $utilSvc->auditContactHours($appId);
        TestAssert::assertSame(1, count($contactAudit['deficiencies']));
        TestAssert::assertSame('CC101', $contactAudit['deficiencies'][0]['course_code']);
        TestAssert::assertSame(5.0, $contactAudit['deficiencies'][0]['required_hrs_wk']);
        TestAssert::assertSame(90.0, $contactAudit['deficiencies'][0]['required_hrs_sem']);

        // Register a lab room and schedule EXISTING + INCOMING sections with an overlap + capacity overrun
        $labRoomId = $utilSvc->addRoom('CLAB-1', 'LAB', 35);
        $utilSvc->addSchedule($appId, $okCourseId, $labRoomId, 'BSCS-1A', 'EXISTING', 30, 'MON', '08:00:00', '11:00:00', 'Dean A');
        $utilSvc->addSchedule($appId, $underCourseId, $labRoomId, 'BSCS-1B', 'INCOMING', 42, 'MON', '10:00:00', '13:00:00', 'Dean A');

        $util = $utilSvc->evaluateUtilization($appId);
        TestAssert::assertSame(1, count($util['conflicts']));
        TestAssert::assertSame(1, count($util['capacity_overruns']));
        TestAssert::assertTrue($util['rooms'][0]['scheduled_hrs_wk'] > 0.0);

        $csv = $utilSvc->exportCsv($appId);
        TestAssert::assertContains('CLAB-1', $csv);
        TestAssert::assertContains('BSCS-1A', $csv);
        TestAssert::assertContains('Dean A', $csv);
    },
];
