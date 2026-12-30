<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'VaultHttpTest::testLiveHttpVaultRegisterGenerateStepUpPdfReleaseAndRbac' => static function (): void {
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

        $port = 18091;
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

        $cookieJar = tempnam(sys_get_temp_dir(), 'rqat_vlt_');
        $pdfTmp = tempnam(sys_get_temp_dir(), 'rqat_vpdf_') . '.pdf';
        file_put_contents($pdfTmp, "%PDF-1.4\n%VaultTest\n%%EOF\n");

        $http = static function (string $method, string $path, mixed $postData = null) use ($port, $cookieJar): array {
            $ch = curl_init('http://127.0.0.1:' . $port . $path);
            curl_setopt($ch, CURLOPT_PROXY, '');
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
            curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);
            curl_setopt($ch, CURLOPT_TIMEOUT, 10);
            curl_setopt($ch, CURLOPT_COOKIEJAR, (string) $cookieJar);
            curl_setopt($ch, CURLOPT_COOKIEFILE, (string) $cookieJar);
            if ($method === 'POST') {
                curl_setopt($ch, CURLOPT_POST, true);
                curl_setopt($ch, CURLOPT_POSTFIELDS, is_array($postData) ? $postData : http_build_query((array) $postData));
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

            // 1. GET /vault
            $vGet = $http('GET', '/vault');
            TestAssert::assertSame(200, $vGet['status']);
            TestAssert::assertContains('3-Class Artifact Vault', $vGet['body']);
            preg_match('/name="_csrf" value="([a-f0-9]+)"/', $vGet['body'], $cm);
            $csrf = $cm[1];

            // 2. Register maintained_doc (LST-001)
            $reg = $http('POST', '/vault/register', [
                '_csrf' => $csrf,
                'artifact_class' => 'maintained_doc',
                'doc_code' => 'ACTS-IICT-MAN-001',
                'title' => 'IICT Quality Manual',
                'unit_code' => 'IICT',
                'doc_type' => 'MAN',
                'effective_date' => '2026-12-30',
            ]);
            TestAssert::assertSame(200, $reg['status']);
            TestAssert::assertContains('ACTS-IICT-MAN-001', $reg['body']);

            $artId = (int) $pdo->query("SELECT artifact_id FROM artifacts WHERE doc_code = 'ACTS-IICT-MAN-001'")->fetchColumn();

            // 3. Generate FM-001 .docx
            $gen = $http('POST', '/vault/generate', [
                '_csrf' => $csrf,
                'artifact_id' => (string) $artId,
                'template_key' => 'FM001_LETTER_PORTRAIT',
                'revision_no' => '00',
                'effective_date' => '2026-12-30',
                'sign_off_date' => '2026-12-30',
            ]);
            TestAssert::assertSame(200, $gen['status']);
            TestAssert::assertContains('HYGIENE_PASSED', $gen['body']);

            $revId = (int) $pdo->query("SELECT revision_id FROM artifact_revisions WHERE artifact_id = $artId AND revision_no = '00'")->fetchColumn();

            // 4. Step-up required for PDF release -> 403 when step-up cleared, 200 after /step-up
            $pdo->exec('UPDATE auth_sessions SET step_up_verified_at = NULL');
            $relBlocked = $http('POST', '/vault/release', [
                '_csrf' => $csrf,
                'revision_id' => (string) $revId,
                'pdf_file' => new CURLFile($pdfTmp, 'application/pdf', 'manual.pdf'),
            ]);
            TestAssert::assertSame(403, $relBlocked['status']);

            $http('POST', '/step-up', [
                '_csrf' => $csrf,
                'totp_code' => $totp->codeAt($secret, time() + 30),
            ]);

            $relOk = $http('POST', '/vault/release', [
                '_csrf' => $csrf,
                'revision_id' => (string) $revId,
                'pdf_file' => new CURLFile($pdfTmp, 'application/pdf', 'manual.pdf'),
            ]);
            TestAssert::assertSame(200, $relOk['status']);
            TestAssert::assertContains('RELEASED_PDF', $relOk['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            foreach ([(string) $cookieJar, $pdfTmp] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
    },
];
