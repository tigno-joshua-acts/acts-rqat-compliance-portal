<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'RoadmapHttpTest::testLiveHttpRoadmapPreIssuanceAndGrCqi' => static function (): void {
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

        $port = 18095;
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

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_rm_');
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

            $page = $http('GET', '/roadmap?application_id=' . $appId);
            TestAssert::assertSame(200, $page['status']);
            TestAssert::assertContains('GP-to-GR Longitudinal Roadmap', $page['body']);
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page['body'], $cm);
            $csrf = $cm[1] ?? '';

            $badCsrf = $http('POST', '/roadmap/pre-issuance', ['_csrf' => 'bad', 'application_id' => $appId, 'full_name' => 'A', 'role_label' => 'Chair', 'commitment_ref' => 'LOC-1']);
            TestAssert::assertSame(403, $badCsrf['status']);

            $convRes = $http('POST', '/roadmap/pre-issuance', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'full_name' => 'Prof. Marco Reyes',
                'role_label' => 'Program Chair',
                'commitment_ref' => 'LOC-2026-01',
                'notarized_contract_ref' => 'CON-01',
                'resignation_clearance_ref' => 'RES-01',
                'file_201_ref' => '201-01',
                'payroll_plantilla_ref' => 'PL-01',
                'status' => 'CONVERTED',
            ]);
            TestAssert::assertSame(200, $convRes['status']);
            TestAssert::assertContains('Pre-Issuance conversion saved.', $convRes['body']);

            $grRes = $http('POST', '/roadmap/gr-cqi', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'capstone_outputs_verified' => '1',
                'academic_year' => '2026-2027',
                'po_code' => 'PO-01',
                'target_pct' => '80',
                'attained_pct' => '85',
                'research_budget_pct' => '3.5',
            ]);
            TestAssert::assertSame(200, $grRes['status']);
            TestAssert::assertContains('GR checklist &amp; CQI saved.', $grRes['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if (file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
