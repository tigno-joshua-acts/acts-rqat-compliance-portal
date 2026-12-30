<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'CalculatorHttpTest::testLiveHttpCalculatorsLeadershipFacultyAndLibLab' => static function (): void {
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

        $port = 18093;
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

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_calc_');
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
            $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
            $appId = (int) $pdo->lastInsertId();

            $page = $http('GET', '/calculators?application_id=' . $appId);
            TestAssert::assertSame(200, $page['status']);
            TestAssert::assertContains('Quantitative Calculators', $page['body']);
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page['body'], $cm);
            $csrf = $cm[1] ?? '';

            $badCsrf = $http('POST', '/calculators/leadership', ['_csrf' => 'bad', 'application_id' => $appId, 'role' => 'DEAN', 'full_name' => 'Dr. X']);
            TestAssert::assertSame(403, $badCsrf['status']);

            $leadRes = $http('POST', '/calculators/leadership', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'role' => 'DEAN',
                'full_name' => 'Dr. Elena Santos',
                'recency_route' => 'ALLIED_DOCTORATE_10_IN_12',
                'relevant_years_in_window' => '10',
                'so_cav_verified' => '1',
                'non_ft_elsewhere_cleared' => '1',
                'letter_of_commitment_filed' => '1',
            ]);
            TestAssert::assertSame(200, $leadRes['status']);
            TestAssert::assertContains('Leadership record saved.', $leadRes['body']);

            $facRes = $http('POST', '/calculators/faculty', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'faculty_code' => 'FAC-101',
                'full_name' => 'Prof. One',
                'employment_type' => 'FT',
                'degree_tier' => 'MSCS',
                'is_cs_degree' => '1',
                'quorum_home_application_id' => $appId,
                'course_code' => 'CC101',
                'faculty_room_pcs' => '5',
                'fte_faculty_count' => '9',
                'admin_headcount' => '2',
            ]);
            TestAssert::assertSame(200, $facRes['status']);
            TestAssert::assertContains('Faculty &amp; inventory updated.', $facRes['body']);

            $libLabRes = $http('POST', '/calculators/library-lab', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'student_population' => '500',
                'titles_count' => '3000',
                'filipiniana_titles' => '300',
                'last_5yr_titles' => '600',
                'prof_courses_count' => '20',
                'books_per_prof_course_min' => '5',
                'journals_count' => '3',
                'periodicals_count' => '50',
                'seating_capacity' => '75',
                'ft_librarians' => '1',
                'ft_library_staff' => '1',
                'e_db_active' => '1',
                'collection_policy_5pt' => '1',
                'consortia_moa_notarized' => '1',
                'total_workstations' => '100',
                'largest_lab_class_size' => '40',
                'lab_room_workstations' => '40',
                'bandwidth_mbps' => '50',
            ]);
            TestAssert::assertSame(200, $libLabRes['status']);
            TestAssert::assertContains('Library &amp; Lab calculators updated.', $libLabRes['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if (file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
