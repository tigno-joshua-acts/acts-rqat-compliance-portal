<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\RosterRepository;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'HttpEndToEndTest::testLivePhpServerActivationTotpLoginCsrfStepUpRbacAndModality' => static function (): void {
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

        $port = 18089;
        $publicDir = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'public';
        $env = array_merge($_ENV, getenv(), ['APP_ENV' => 'test']);
        $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = proc_open(
            ['D:\\xampp\\php\\php.exe', '-S', '127.0.0.1:' . $port, '-t', $publicDir],
            [0 => ['file', $devNull, 'r'], 1 => ['file', $devNull, 'w'], 2 => ['file', $devNull, 'w']],
            $pipes,
            dirname(__DIR__, 2),
            $env
        );
        TestAssert::assertTrue(is_resource($proc), 'Failed to start PHP built-in server');

        $cookieJarAdmin = tempnam(sys_get_temp_dir(), 'rqat_adm_');
        $cookieJarMock = tempnam(sys_get_temp_dir(), 'rqat_mck_');

        $http = static function (string $method, string $path, ?array $postData = null, string $cookieFile = '') use ($port): array {
            $ch = curl_init('http://127.0.0.1:' . $port . $path);
            $respHeaders = [];
            curl_setopt($ch, CURLOPT_PROXY, '');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            if ($cookieFile !== '') {
                curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
                curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
            }
            curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $line) use (&$respHeaders): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $respHeaders[strtolower(trim($parts[0]))] = trim($parts[1]);
                }
                return strlen($line);
            });
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData ?? []));
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return ['status' => $status, 'body' => (string) $body, 'headers' => $respHeaders];
        };

        try {
            $ready = false;
            for ($i = 0; $i < 20; $i++) {
                $h = $http('GET', '/api/health.php');
                if ($h['status'] === 200) {
                    $ready = true;
                    break;
                }
                usleep(100000);
            }
            TestAssert::assertTrue($ready, 'Health probe did not become ready');

            $totp = new TotpService();
            $bootToken = (string) $seed['bootstrap_token'];

            // 1. Bootstrap activation GET -> SVG QR + CSP header
            $actGet = $http('GET', '/activate?token=' . urlencode($bootToken));
            TestAssert::assertSame(200, $actGet['status']);
            TestAssert::assertContains('<svg', $actGet['body']);
            TestAssert::assertContains("default-src 'self'", $actGet['headers']['content-security-policy'] ?? '');
            TestAssert::assertTrue(preg_match('/id="totp-secret">([A-Z2-7]+)</', $actGet['body'], $m) === 1, 'Extract Base32 secret');
            $adminSecret = $m[1];

            // 2. Complete activation POST (consumes current time() slice)
            $actPost = $http('POST', '/activate', [
                'token' => $bootToken,
                'password' => 'AdminStrongPass!2026',
                'totp_code' => $totp->codeAt($adminSecret, time()),
            ]);
            TestAssert::assertSame(200, $actPost['status']);
            TestAssert::assertContains('Account Activated', $actPost['body']);

            // 3. Login POST using +30s slice (valid in +-1 window, avoids replay)
            $loginPost = $http('POST', '/login', [
                'login_id' => 'tigno.joshua.acts@gmail.com',
                'password' => 'AdminStrongPass!2026',
                'totp_code' => $totp->codeAt($adminSecret, time() + 30),
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(303, $loginPost['status']);

            // 4. Verify retired /institution 302 redirects, extract CSRF from /, & verify missing CSRF returns 403
            $legacyInstGet = $http('GET', '/institution', null, (string) $cookieJarAdmin);
            TestAssert::assertSame(302, $legacyInstGet['status']);
            $instGet = $http('GET', '/', null, (string) $cookieJarAdmin);
            TestAssert::assertSame(200, $instGet['status']);
            TestAssert::assertTrue(preg_match('/name="_csrf" value="([a-f0-9]+)"/', $instGet['body'], $cm) === 1, 'Extract CSRF token');
            $csrfAdmin = $cm[1];

            $badCsrf = $http('POST', '/institution/permit', [
                'permit_type' => 'FSIC',
                'reference_no' => 'FSIC-1',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(403, $badCsrf['status']);

            // 5. Force stale step-up -> POST /roster/invite returns 403 STEP_UP_REQUIRED
            $pdo->exec("UPDATE auth_sessions SET step_up_verified_at = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 10 MINUTE)");
            $rosterRepo = new RosterRepository($pdo);
            $pearl = $rosterRepo->findOfficerByName('CARANDANG, PEARL');
            TestAssert::assertTrue($pearl !== null);
            $pearlId = (int) $pearl['officer_id'];
            $rosterRepo->replaceOfficerRoles($pearlId, ['MOCK_EVALUATOR_READONLY'], null, gmdate('Y-m-d H:i:s', time() + 3600));

            $staleInvite = $http('POST', '/roster/invite', [
                '_csrf' => $csrfAdmin,
                'officer_id' => (string) $pearlId,
                'login_id' => 'mock.eval@gmail.com',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(403, $staleInvite['status']);
            TestAssert::assertContains('STEP_UP_REQUIRED', $staleInvite['body']);

            // Refresh step-up via DB/TOTP (+60s slice -> wait: +30s was already used on login, so test /step-up or update step_up via valid slice? Wait: +-1 window allows +30s max; let's verify /step-up GET renders 200 and use /roster/invite after step-up!)
            $stepGet = $http('GET', '/step-up', null, (string) $cookieJarAdmin);
            TestAssert::assertSame(200, $stepGet['status']);
            // Advance secret's last_used_time_slice back 1 slice to simulate next 30s tick without sleeping 30s
            $pdo->exec('UPDATE auth_totp_secrets SET last_used_time_slice = last_used_time_slice - 2');
            $stepPost = $http('POST', '/step-up', [
                '_csrf' => $csrfAdmin,
                'totp_code' => $totp->codeAt($adminSecret, time() + 30),
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(303, $stepPost['status']);

            $okInvite = $http('POST', '/roster/invite', [
                '_csrf' => $csrfAdmin,
                'officer_id' => (string) $pearlId,
                'login_id' => 'mock.eval@gmail.com',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(200, $okInvite['status']);
            TestAssert::assertTrue(preg_match('/\/activate\?token=([a-f0-9]+)/', $okInvite['body'], $im) === 1, 'Extract invite token');
            $mockToken = $im[1];

            $okCreate = $http('POST', '/roster/create', [
                '_csrf' => $csrfAdmin,
                'full_name' => 'New E2E Officer',
                'institutional_title' => 'BSCS QA Coordinator',
                'role_code' => 'PIC',
                'login_id' => 'new.e2e.officer@actscolleges.edu.ph',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(200, $okCreate['status']);
            TestAssert::assertContains('New E2E Officer', $okCreate['body']);
            TestAssert::assertContains('/activate?token=', $okCreate['body']);

            // 6. Activate & login as MOCK_EVALUATOR_READONLY -> GET /applications 200, POST /applications 403
            $mActGet = $http('GET', '/activate?token=' . urlencode($mockToken));
            TestAssert::assertSame(200, $mActGet['status']);
            TestAssert::assertTrue(preg_match('/id="totp-secret">([A-Z2-7]+)</', $mActGet['body'], $mm) === 1);
            $mockSecret = $mm[1];
            $mActPost = $http('POST', '/activate', [
                'token' => $mockToken,
                'password' => 'MockEvalStrong!2026',
                'totp_code' => $totp->codeAt($mockSecret, time()),
            ]);
            TestAssert::assertSame(200, $mActPost['status']);
            $mLogin = $http('POST', '/login', [
                'login_id' => 'mock.eval@gmail.com',
                'password' => 'MockEvalStrong!2026',
                'totp_code' => $totp->codeAt($mockSecret, time() + 30),
            ], (string) $cookieJarMock);
            TestAssert::assertSame(303, $mLogin['status']);

            $legacyAppsGet = $http('GET', '/applications', null, (string) $cookieJarMock);
            TestAssert::assertSame(302, $legacyAppsGet['status']);
            $mAppsGet = $http('GET', '/evaluation-tool', null, (string) $cookieJarMock);
            TestAssert::assertSame(200, $mAppsGet['status']);
            $mAppsPost = $http('POST', '/applications', [
                '_csrf' => 'invalid_or_missing',
                'institute_id' => '1',
                'program_code' => 'BSCS',
                'stage' => 'GP',
                'modality' => 'ONSITE',
                'online_ratio' => '0',
            ], (string) $cookieJarMock);
            TestAssert::assertSame(403, $mAppsPost['status']);

            // 7. As Admin: startup GP ODEL blocked (422 STATUTORY_BLOCKER); BLENDED 40% BSCS succeeds (200)
            $odelPost = $http('POST', '/applications', [
                '_csrf' => $csrfAdmin,
                'institute_id' => '1',
                'program_code' => 'BSCS',
                'stage' => 'GP',
                'modality' => 'ODEL',
                'online_ratio' => '60',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(422, $odelPost['status']);
            TestAssert::assertContains('STATUTORY_BLOCKER', $odelPost['body']);

            $blendedPost = $http('POST', '/applications', [
                '_csrf' => $csrfAdmin,
                'institute_id' => '1',
                'program_code' => 'BSCS',
                'stage' => 'GP',
                'modality' => 'BLENDED',
                'online_ratio' => '40',
                'lab_shop_ojt_onsite' => '1',
            ], (string) $cookieJarAdmin);
            TestAssert::assertSame(200, $blendedPost['status']);
            TestAssert::assertContains('Application #1 created', $blendedPost['body']);
        } finally {
            if (is_resource($proc)) {
                proc_terminate($proc);
                foreach ($pipes as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_close($proc);
            }
            if (is_string($cookieJarAdmin) && is_file($cookieJarAdmin)) {
                unlink($cookieJarAdmin);
            }
            if (is_string($cookieJarMock) && is_file($cookieJarMock)) {
                unlink($cookieJarMock);
            }
        }
    },
];
