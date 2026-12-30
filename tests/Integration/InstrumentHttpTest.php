<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ApplicationIntakeService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'InstrumentHttpTest::testLiveHttpInstrumentAndPsgCatalogFlows' => static function (): void {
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

        $iictId = (int) $pdo->query("SELECT institute_id FROM institutes WHERE code = 'IICT'")->fetchColumn();
        $institutionId = (int) $pdo->query('SELECT institution_id FROM institution_profile LIMIT 1')->fetchColumn();
        $actorId = (int) (new RosterRepository($pdo))->listOfficersWithRoles()[0]['officer_id'];
        $app = (new ApplicationIntakeService($pdo))->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSCS',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
        ], $actorId);
        $appId = (int) $app['application_id'];

        $port = 18090;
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
        TestAssert::assertTrue(is_resource($proc), 'Failed to start PHP server');

        $cookieJar = tempnam(sys_get_temp_dir(), 'rqat_inst_');
        $http = static function (string $method, string $path, ?array $postData = null) use ($port, $cookieJar): array {
            $ch = curl_init('http://127.0.0.1:' . $port . $path);
            curl_setopt($ch, CURLOPT_PROXY, '');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 5);
            curl_setopt($ch, CURLOPT_COOKIEJAR, (string) $cookieJar);
            curl_setopt($ch, CURLOPT_COOKIEFILE, (string) $cookieJar);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, http_build_query($postData ?? []));
            }
            $body = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            return ['status' => $status, 'body' => (string) $body];
        };

        try {
            $ready = false;
            for ($i = 0; $i < 20; $i++) {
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
            $secret = $m[1];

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

            // 1. GET /instrument renders 22 rows + SB-01..07 + supplemental checks
            $instPage = $http('GET', '/instrument?application_id=' . $appId);
            TestAssert::assertSame(200, $instPage['status']);
            TestAssert::assertContains('LIBRARY_CMO_22_S2021', $instPage['body']);
            TestAssert::assertContains('SB-07', $instPage['body']);
            TestAssert::assertContains('SAS_RA_10173_DPO', $instPage['body']);

            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $instPage['body'], $cm);
            $csrf = $cm[1];

            // 2. POST /instrument/row updates status
            $rowPost = $http('POST', '/instrument/row', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'section_code' => 'ESTABLISHMENT',
                'status' => 'COMPLIED',
                'severity' => 'NONE',
                'drive_url' => 'https://drive.google.com/drive/folders/sec-verified',
                'evidence_notes' => 'SEC verified',
            ]);
            TestAssert::assertSame(200, $rowPost['status']);
            TestAssert::assertContains('Instrument row updated', $rowPost['body']);

            // 3. GET /psg-catalog lists 7 PSGs; clearing step-up triggers 403 until /step-up completes
            $psgGet = $http('GET', '/psg-catalog');
            TestAssert::assertSame(200, $psgGet['status']);
            TestAssert::assertContains('CMO No. 25, s. 2015', $psgGet['body']);

            $pdo->exec('UPDATE auth_sessions SET step_up_verified_at = NULL');
            $psgBlocked = $http('POST', '/psg-catalog', [
                '_csrf' => $csrf,
                'program_code' => 'BSIT',
                'title' => 'Bachelor of Science in Information Technology',
                'cmo_basis' => 'CMO No. 25, s. 2015',
                'institute_code' => 'IICT',
                'total_units' => '150',
            ]);
            TestAssert::assertSame(403, $psgBlocked['status']);

            $http('POST', '/step-up', [
                '_csrf' => $csrf,
                'totp_code' => $totp->codeAt($secret, time() + 30),
            ]);

            $psgOk = $http('POST', '/psg-catalog', [
                '_csrf' => $csrf,
                'program_code' => 'BSIT',
                'title' => 'Bachelor of Science in Information Technology',
                'cmo_basis' => 'CMO No. 25, s. 2015',
                'institute_code' => 'IICT',
                'total_units' => '150',
            ]);
            TestAssert::assertSame(200, $psgOk['status']);
            TestAssert::assertContains('BSIT', $psgOk['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if (is_file((string) $cookieJar)) {
                unlink((string) $cookieJar);
            }
        }
    },
];
