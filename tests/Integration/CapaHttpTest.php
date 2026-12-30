<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\Seeder;
use App\Security\TotpService;

return [
    'CapaHttpTest::testLiveHttpCapaIngestionLifecycleAndGateC' => static function (): void {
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

        $port = 18096;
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

        $cookieFile = tempnam(sys_get_temp_dir(), 'rqat_capa_http_');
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

        $validPdf = tempnam(sys_get_temp_dir(), 'rqat_pdf_') . '.pdf';
        file_put_contents($validPdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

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

            $unauth = $http('GET', '/capa');
            TestAssert::assertSame(303, $unauth['status']);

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
            $officerId = (int) $pdo->query('SELECT officer_id FROM officers LIMIT 1')->fetchColumn();
            $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'Bachelor of Science in Computer Science', 'CMO No. 25, s. 2015', 'GP', 'HELD_IN_ABEYANCE')");
            $appId = (int) $pdo->lastInsertId();

            $capa = $http('GET', '/capa?application_id=' . $appId);
            TestAssert::assertSame(200, $capa['status']);
            TestAssert::assertContains('Post-RQAT CAPA', $capa['body']);

            preg_match('/name="_csrf"\s+value="([^"]+)"/', $capa['body'], $m);
            $csrf = $m[1] ?? '';

            // CSRF rejection check
            $badCsrf = $http('POST', '/capa/evaluations', ['_csrf' => 'invalid', 'application_id' => $appId]);
            TestAssert::assertSame(403, $badCsrf['status']);

            // Ingest RQAT evaluation
            $evalPost = $http('POST', '/capa/evaluations', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'ched_reference_no' => 'CHED-NCR-2026-088',
                'evaluation_date' => '2026-05-01',
                'evaluators_list' => 'Dr. C. Mendoza',
                'overall_action' => 'HELD_IN_ABEYANCE',
                'ched_errata_notes' => 'Program code typo on page 12.',
            ]);
            TestAssert::assertSame(200, $evalPost['status']);
            TestAssert::assertContains('CHED-NCR-2026-088', $evalPost['body']);

            preg_match('/name="evaluation_id"\s+value="(\d+)"/', $evalPost['body'], $em);
            $evalId = (int) ($em[1] ?? 1);

            // Add CAPA finding + Sign Gate C -> Export Packet
            $findingPost = $http('POST', '/capa/findings', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'evaluation_id' => $evalId,
                'finding_code' => 'F-01',
                'instrument_part' => 'PART_II',
                'page_citation' => 'Part II p. 3',
                'instrument_row_ref' => 'II.B.1 Library Titles',
                'rqat_remark' => 'Provide updated accession list',
                'atomic_deliverable' => 'Upload signed accession summary PDF',
                'lead_pic_officer_id' => (string) $officerId,
                'target_date' => '2027-01-15',
                'directive_ref' => 'ACTS-2026-LTR-002',
                'staged_file_path' => $validPdf,
                'gdrive_url' => 'https://drive.google.com/file/d/f01-ok/view',
                'viewer_access_verified' => '1',
                'mock_status' => 'COMPLIED',
                'mock_remarks' => 'Verified',
            ]);
            TestAssert::assertSame(200, $findingPost['status']);
            TestAssert::assertContains('F-01', $findingPost['body']);

            $gatePost = $http('POST', '/capa/gate-c', [
                '_csrf' => $csrf,
                'application_id' => $appId,
                'evaluation_id' => $evalId,
            ]);
            TestAssert::assertSame(200, $gatePost['status']);
            TestAssert::assertContains('SIGNED_READY', $gatePost['body']);
        } finally {
            proc_terminate($proc);
            proc_close($proc);
            if ($cookieFile !== false && file_exists($cookieFile)) {
                unlink($cookieFile);
            }
            if (file_exists($validPdf)) {
                unlink($validPdf);
            }
        }
    },
];
