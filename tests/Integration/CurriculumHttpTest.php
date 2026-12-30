<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'CurriculumHttpTest::testLiveHttpCurriculumUtilizationObtlAndObeIpr' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        $seed = Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );

        $port = 18092;
        $publicDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
        $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $env = array_merge($_ENV, getenv(), ['APP_ENV' => 'test']);
        $proc = proc_open(
            ['D:\\xampp\\php\\php.exe', '-S', '127.0.0.1:' . $port, '-t', $publicDir],
            [0 => ['file', $devNull, 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env
        );
        TestAssert::assertTrue(is_resource($proc), 'PHP built-in server must start');

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_curr_');
        $http = static function (string $method, string $path, array $post = []) use ($port, $cookieFile): array {
            $ch = curl_init('http://127.0.0.1:' . $port . $path);
            curl_setopt($ch, CURLOPT_PROXY, '');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($post));
            }
            $body = (string) curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['status' => $status, 'body' => $body];
        };

        try {
            $ready = false;
            for ($i = 0; $i < 25; $i++) {
                if ($http('GET', '/api/health.php')['status'] === 200) {
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            TestAssert::assertTrue($ready, 'Health probe ready');

            $totp = new TotpService();
            $bootToken = (string) $seed['bootstrap_token'];
            $actGet = $http('GET', '/activate?token=' . urlencode($bootToken));
            preg_match('/id="totp-secret">([A-Z2-7]+)</', $actGet['body'], $m);
            $secret = $m[1] ?? '';
            TestAssert::assertTrue($secret !== '', 'TOTP secret must appear on activation page');

            $http('POST', '/activate', [
                'token' => $bootToken,
                'password' => 'AdminStrongPass!2026',
                'totp_code' => $totp->codeAt($secret, time() - 30),
            ]);
            $login = $http('POST', '/login', [
                'login_id' => 'tigno.joshua.acts@gmail.com',
                'password' => 'AdminStrongPass!2026',
                'totp_code' => $totp->codeAt($secret, time()),
            ]);
            TestAssert::assertSame(303, $login['status']);

            $instId = (int) $pdo->query('SELECT institution_id FROM institution_profile LIMIT 1')->fetchColumn();
            $instituteId = (int) $pdo->query('SELECT institute_id FROM institutes LIMIT 1')->fetchColumn();
            $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'Bachelor of Science in Computer Science', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
            $appId = (int) $pdo->lastInsertId();
            TestAssert::assertTrue($appId > 0);

            // GET /curriculum
            $currPage = $http('GET', '/curriculum?application_id=' . $appId);
            TestAssert::assertSame(200, $currPage['status']);
            TestAssert::assertContains('Curriculum &amp; OBE Workspace', $currPage['body']);
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $currPage['body'], $cm2);
            $csrf = $cm2[1] ?? '';

            // Bad CSRF -> 403
            $badCsrf = $http('POST', '/curriculum/courses', [
                '_csrf' => 'invalid-token',
                'application_id' => $appId,
                'year_level' => 1,
                'semester' => '1',
                'course_code' => 'CC101',
                'course_title' => 'Intro to Computing',
                'course_cluster' => 'PSG_CORE',
                'lec_units' => '2',
                'lab_units' => '1',
            ]);
            TestAssert::assertSame(403, $badCsrf['status']);

            // Valid POST /curriculum/courses -> 200
            $addCourse = $http('POST', '/curriculum/courses', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'year_level' => 1,
                'semester' => '1',
                'course_code' => 'CC101',
                'course_title' => 'Intro to Computing',
                'course_cluster' => 'PSG_CORE',
                'lec_units' => '2',
                'lab_units' => '1',
                'scheduled_contact_hours_wk' => '5',
            ]);
            TestAssert::assertSame(200, $addCourse['status']);
            TestAssert::assertContains('Course saved.', $addCourse['body']);
            $courseId = (int) $pdo->query("SELECT course_id FROM curriculum_courses WHERE application_id = $appId AND course_code = 'CC101'")->fetchColumn();
            TestAssert::assertTrue($courseId > 0);

            // POST /curriculum/utilization -> 200 and GET /curriculum/utilization/export -> 200 CSV
            $addSched = $http('POST', '/curriculum/utilization', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'room_code' => 'CLAB-101',
                'room_type' => 'LAB',
                'capacity' => '35',
                'course_id' => $courseId,
                'section_code' => 'BSCS-1A',
                'cohort_type' => 'INCOMING',
                'section_size' => '30',
                'day_of_week' => 'MON',
                'start_time' => '08:00:00',
                'end_time' => '11:00:00',
                'signed_by' => 'Dean IICT',
            ]);
            TestAssert::assertSame(200, $addSched['status']);
            TestAssert::assertContains('Room schedule saved.', $addSched['body']);

            $csvRes = $http('GET', '/curriculum/utilization/export?application_id=' . $appId);
            TestAssert::assertSame(200, $csvRes['status']);
            TestAssert::assertContains('CLAB-101', $csvRes['body']);
            TestAssert::assertContains('BSCS-1A', $csvRes['body']);

            // POST /curriculum/obtl and POST /curriculum/obe-ipr -> 200
            $obtlRes = $http('POST', '/curriculum/obtl', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'course_id' => $courseId,
                'po_code' => 'PO-01',
                'po_level' => 'I',
                'po_mapped' => '1',
                'performance_indicators_aligned' => '1',
                'rubrics_attached' => '1',
                'prepared_by_name' => 'Prof. Cruz',
                'prepared_by_signed' => '1',
                'content_matches_title' => '1',
                'drive_url' => 'https://drive.google.com/file/d/obtl-cc101',
            ]);
            TestAssert::assertSame(200, $obtlRes['status']);
            TestAssert::assertContains('OBTLP saved.', $obtlRes['body']);

            $obeIprRes = $http('POST', '/curriculum/obe-ipr', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'deliverable_code' => 'PROGRAM_ASSESSMENT_SYSTEM',
                'status' => 'COMPLIED',
                'drive_url' => 'https://drive.google.com/file/d/bscs-assess',
                'bot_resolution_no' => 'BOT-RES-2026-09',
                'president_signed' => '1',
                'toc_clean' => '1',
                'disclosure_forms_attached' => '1',
                'open_source_cc_rules_present' => '1',
                'ipr_drive_url' => 'https://drive.google.com/file/d/ipr-bscs',
            ]);
            TestAssert::assertSame(200, $obeIprRes['status']);
            TestAssert::assertContains('OBE/ISA &amp; IPR updated.', $obeIprRes['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if (file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
