<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\DeliverablesV3Seeder;
use App\Domain\Seeder;
use App\Domain\MigrationService;
use App\Security\TotpService;

return [
    'HttpEndToEndTest::testLiveV4PasswordLoginTotpGateWorkbenchApiAndRedirects' => static function (): void {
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
            dirname(__DIR__, 2) . '/scripts/fixtures/acts_profile.json',
            dirname(__DIR__, 2) . '/scripts/fixtures/psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );
        DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        (new MigrationService($pdo))->backfill();

        $port = 18099;
        $publicDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
        $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $env = array_merge($_ENV, getenv(), ['APP_ENV' => 'test']);
        $proc = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $publicDir, $publicDir . DIRECTORY_SEPARATOR . 'index.php'],
            [0 => ['file', $devNull, 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env
        );
        TestAssert::assertTrue(is_resource($proc), 'PHP built-in server must start');
        for ($w = 0; $w < 150; $w++) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.1);
            if (is_resource($sock)) {
                fclose($sock);
                break;
            }
            usleep(20000);
        }

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_v4_');
        $http = static function (string $method, string $path, array|string $body = [], bool $isJson = false) use ($port, $cookieFile): array {
            $ch = curl_init('http://127.0.0.1:' . $port . $path);
            curl_setopt($ch, CURLOPT_PROXY, '');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
            curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                if ($isJson) {
                    curl_setopt($ch, CURLOPT_HTTPHEADER, ['Content-Type: application/json']);
                    curl_setopt($ch, CURLOPT_POSTFIELDS, is_string($body) ? $body : json_encode($body));
                } else {
                    curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($body) ? http_build_query($body) : $body);
                }
            }
            $resp = (string) curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
            return ['status' => $status, 'body' => $resp];
        };

        try {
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

            // Step 1: Password-only /login -> redirects to /verify-totp
            $loginPage = $http('GET', '/login');
            TestAssert::assertSame(200, $loginPage['status']);
            preg_match('/name="_login_csrf" value="([^"]+)"/', $loginPage['body'], $lm);
            $loginCsrf = $lm[1] ?? '';

            $loginPost = $http('POST', '/login', [
                '_login_csrf' => $loginCsrf,
                'login_id' => 'tigno.joshua.acts@gmail.com',
                'password' => 'AdminStrongPass!2026',
            ]);
            TestAssert::assertSame(303, $loginPost['status']);

            // Under PENDING_VERIFY, /api/tracker/update must return 403 JSON (never 303 HTML)
            $apiBlocked = $http('POST', '/api/tracker/update', ['deliverable_id' => 1], true);
            TestAssert::assertSame(403, $apiBlocked['status'], 'Got body: ' . $apiBlocked['body']);
            $apiBlockedJson = json_decode($apiBlocked['body'], true);
            TestAssert::assertTrue(is_array($apiBlockedJson) && ($apiBlockedJson['ok'] ?? true) === false, 'API under TOTP gate must return JSON 403');

            // Step 2: /verify-totp
            $verPage = $http('GET', '/verify-totp');
            TestAssert::assertSame(200, $verPage['status']);
            preg_match('/name="_csrf" value="([^"]+)"/', $verPage['body'], $cm);
            $csrf = $cm[1] ?? '';

            $verPost = $http('POST', '/verify-totp', [
                '_csrf' => $csrf,
                'totp_code' => $totp->codeAt($secret, time()),
            ]);
            TestAssert::assertSame(303, $verPost['status']);

            // Core V4 routes
            foreach (['/', '/tracker', '/evaluation-tool?program=BSCS', '/criterion?program=BSCS&section_id=1', '/roster'] as $route) {
                $r = $http('GET', $route);
                TestAssert::assertSame(200, $r['status'], 'Route must return 200: ' . $route);
            }

            // Presence ping
            $ping = $http('POST', '/api/presence/ping', ['_csrf' => $csrf, 'current_path' => '/tracker'], true);
            TestAssert::assertSame(200, $ping['status']);
            $pingJson = json_decode($ping['body'], true);
            TestAssert::assertTrue(($pingJson['ok'] ?? false) === true && count($pingJson['viewers'] ?? []) >= 1, 'Presence ping must return active viewers');

            // Retired V3 routes return 302
            foreach (['/institution', '/applications', '/curriculum', '/calculators', '/vault', '/workflow', '/capa', '/roadmap', '/psg-catalog', '/workbench', '/my-tasks', '/instrument'] as $old) {
                $r = $http('GET', $old);
                TestAssert::assertSame(302, $r['status'], 'Retired V3 route must 302 redirect: ' . $old);
            }
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if ($cookieFile !== false && file_exists($cookieFile)) {
                unlink($cookieFile);
            }
        }
    },
];
