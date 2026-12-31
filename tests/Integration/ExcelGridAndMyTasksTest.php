<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ExistingFindingsSeeder;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'ExcelGridAndMyTasksTest::testBootstrapDashboardExcelGridExportsAndMyTasks' => static function (): void {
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
        ExistingFindingsSeeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/existing_rqat_seed.json');

        $port = 18097;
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

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_ux_');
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

            // 1. V4 Unified Compliance Dashboard + Sidebar Shell
            $dash = $http('GET', '/');
            TestAssert::assertSame(200, $dash['status']);
            TestAssert::assertContains('/assets/bootstrap.min.css', $dash['body']);
            TestAssert::assertContains('Unified Compliance Dashboard', $dash['body']);
            TestAssert::assertContains('BSCS', $dash['body']);
            TestAssert::assertContains('BSEMC', $dash['body']);
            TestAssert::assertContains('BSIS', $dash['body']);

            // 2. V4 Per-Program Evaluation Tool + Print / Preview (retired .xlsx/.pdf exports)
            $inst = $http('GET', '/evaluation-tool?program=BSCS');
            TestAssert::assertSame(200, $inst['status']);
            TestAssert::assertContains('Print / Preview', $inst['body']);
            TestAssert::assertTrue(!str_contains($inst['body'], 'Export .xlsx'), 'Export .xlsx button must be removed');
            TestAssert::assertTrue(!str_contains($inst['body'], 'Export .pdf'), 'Export .pdf button must be removed');

            $legacyInst = $http('GET', '/instrument');
            TestAssert::assertSame(302, $legacyInst['status']);

            $xlsx = $http('GET', '/instrument/export-xlsx?program=BSCS');
            TestAssert::assertSame(404, $xlsx['status']);

            $pdf = $http('GET', '/instrument/export-pdf?program=BSCS');
            TestAssert::assertSame(404, $pdf['status']);

            $printInst = $http('GET', '/instrument/print?program=BSCS');
            TestAssert::assertSame(200, $printInst['status']);
            TestAssert::assertContains('COMMISSION ON HIGHER EDUCATION', $printInst['body']);

            // 3. V4 Per-Person Tracker + Printable Personal Checklist + retired /my-tasks redirect
            $tasks = $http('GET', '/tracker?officer_id=ALL');
            TestAssert::assertSame(200, $tasks['status']);
            TestAssert::assertContains('Per-Person Tracker', $tasks['body']);
            TestAssert::assertContains('Print / Preview Personal Checklist', $tasks['body']);
            TestAssert::assertContains('trk-stage-summary', $tasks['body']);

            $printTracker = $http('GET', '/tracker/print');
            TestAssert::assertSame(200, $printTracker['status']);
            TestAssert::assertContains('ACTS-RQAT-FM-001', $printTracker['body']);
            TestAssert::assertContains('SUBMISSION MILESTONES', $printTracker['body']);

            $legacyTasks = $http('GET', '/my-tasks');
            TestAssert::assertSame(302, $legacyTasks['status']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if ($cookieFile !== false && file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
