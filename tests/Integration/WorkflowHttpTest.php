<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'WorkflowHttpTest::testLiveHttpWorkflowAntiSelfReviewGate4LockAndBotExpiry' => static function (): void {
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

        $port = 18094;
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

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_wf_');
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

            $page = $http('GET', '/workflow?application_id=' . $appId);
            TestAssert::assertSame(200, $page['status']);
            TestAssert::assertContains('5-Gate Committee Workflow', $page['body']);
            TestAssert::assertContains('GATE 4 LOCKED', $page['body']);
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $page['body'], $cm);
            $csrf = $cm[1] ?? '';

            // Create item authored by logged-in Tigno, advance Gate 1 -> 2, then self-review Gate 2 -> 409 conflict
            $create = $http('POST', '/workflow/items', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'title' => 'BSCS Prospectus',
                'origin_unit' => 'IICT',
                'working_drive_url' => 'https://drive.google.com/file/d/bscs-wf',
            ]);
            TestAssert::assertSame(200, $create['status']);
            $itemId = (int) $pdo->query('SELECT workflow_item_id FROM workflow_items ORDER BY workflow_item_id DESC LIMIT 1')->fetchColumn();

            $adv1 = $http('POST', '/workflow/advance', ['_csrf' => $csrf, 'application_id' => $appId, 'workflow_item_id' => $itemId]);
            TestAssert::assertSame(200, $adv1['status']);
            TestAssert::assertContains('Advanced to Gate 2', $adv1['body']);

            $selfAdv2 = $http('POST', '/workflow/advance', ['_csrf' => $csrf, 'application_id' => $appId, 'workflow_item_id' => $itemId]);
            TestAssert::assertSame(409, $selfAdv2['status']);
            TestAssert::assertContains('GATE_ROUTING_CONFLICT', $selfAdv2['body']);

            // BOT & Expiry POST
            $botRes = $http('POST', '/workflow/bot-expiry', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'category' => 'CURRICULUM',
                'item_title' => 'BSCS Curriculum',
                'omnibus_resolution_no' => 'BOT-RES-2026-10',
                'item_type' => 'FSIC',
                'reference_no' => 'FSIC-2026-01',
                'notarized' => '1',
                'expiry_date' => '2027-01-10',
            ]);
            TestAssert::assertSame(200, $botRes['status']);
            TestAssert::assertContains('BOT &amp; expiry records updated.', $botRes['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if (file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
