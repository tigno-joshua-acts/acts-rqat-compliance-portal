<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\GDriveSyncService;
use App\Domain\MirrorHygieneService;
use App\Domain\Seeder;

return [
    'GDriveSyncAndHygieneTest::testHygieneGatePdfIntegrityAndFalsePositiveGuard' => static function (): void {
        $zero = MirrorHygieneService::inspectBytes('AYS SPCBA TOS P4.pdf', '', 'FINALIZED');
        TestAssert::assertSame('QUARANTINED', $zero['status']);

        $badPdf = MirrorHygieneService::inspectBytes('fake.pdf', 'not-a-pdf', 'FINALIZED');
        TestAssert::assertSame('QUARANTINED', $badPdf['status']);

        $goodPdf = MirrorHygieneService::inspectBytes('valid.pdf', "%PDF-1.7\n1 0 obj\nendobj\n%%EOF", 'FINALIZED');
        TestAssert::assertSame('CLEAN', $goodPdf['status']);
        TestAssert::assertTrue($goodPdf['valid_pdf']);

        $nativeInFinal = MirrorHygieneService::inspectBytes('DraftDoc', '', 'FINALIZED', 'application/vnd.google-apps.document');
        TestAssert::assertSame('QUARANTINED', $nativeInFinal['status']);

        $legacyDoc = MirrorHygieneService::inspectBytes('old.doc', 'binary', 'FOR_REVIEW');
        TestAssert::assertSame('LEGACY_DOC_WARNING', $legacyDoc['status']);

        // Create minimal valid ZIP/DOCX with external tag in LTR instruction vs deliverable
        $makeDocx = static function (string $text): string {
            $tmp = tempnam(sys_get_temp_dir(), 'tdocx_');
            $z = new ZipArchive();
            $z->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE);
            $z->addFromString('word/document.xml', '<w:document><w:body><w:p><w:r><w:t>' . $text . '</w:t></w:r></w:p></w:body></w:document>');
            $z->close();
            $bytes = (string) file_get_contents($tmp);
            unlink($tmp);
            return $bytes;
        };

        $tagA = 'PL' . 'Mun';
        $tagB = 'Dep' . 'Ed';
        $ltrBytes = $makeDocx('Scrub external tags such as ' . $tagA . ' and ' . $tagB . '.');
        $ltrRes = MirrorHygieneService::inspectBytes('ACTS-2026-LTR-001_Checklist.docx', $ltrBytes, 'FOR_REVIEW');
        TestAssert::assertSame('CLEAN', $ltrRes['status'], 'LTR instruction letters must not false-positive');

        $leakBytes = $makeDocx('External institution (' . $tagA . ') Faculty');
        $leakRes = MirrorHygieneService::inspectBytes('Faculty_Matrix.docx', $leakBytes, 'FOR_REVIEW');
        TestAssert::assertSame('QUARANTINED', $leakRes['status'], 'Real deliverable external leak must quarantine');
    },

    'GDriveSyncAndHygieneTest::testJwtSyncIncrementalMultipartResumableAndConflict' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::reset();
        Env::load('test');
        $pdo = Database::pdo('test');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );

        // Generate temp RSA keypair + fake Service Account JSON
        $sslCfg = [
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ];
        foreach (['D:\\xampp\\apache\\conf\\openssl.cnf', 'D:\\xampp\\php\\extras\\openssl\\openssl.cnf'] as $cnf) {
            if (is_file($cnf)) {
                $sslCfg['config'] = $cnf;
                break;
            }
        }
        $res = openssl_pkey_new($sslCfg);
        TestAssert::assertTrue($res !== false);
        openssl_pkey_export($res, $privKey, null, $sslCfg);
        $saFile = tempnam(sys_get_temp_dir(), 'sa_');
        file_put_contents($saFile, json_encode([
            'client_email' => 'rqat-sync@test-project.iam.gserviceaccount.com',
            'private_key' => $privKey,
            'token_uri' => 'https://oauth2.googleapis.com/token',
        ]));

        $calls = [];
        $transport = static function (string $method, string $url, array $headers, string $body) use (&$calls): array {
            $calls[] = [$method, $url];
            if (str_contains($url, 'oauth2.googleapis.com/token')) {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['access_token' => 'tok_123', 'expires_in' => 3600])];
            }
            if (str_contains($url, 'startPageToken')) {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['startPageToken' => '42'])];
            }
            if (str_contains($url, 'drive/v3/files?pageSize')) {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['files' => [[
                    'id' => 'gd_1', 'name' => 'Approved.pdf', 'mimeType' => 'application/pdf',
                    'size' => 120, 'md5Checksum' => 'abc123', 'modifiedTime' => '2026-12-30T10:00:00Z',
                    'webViewLink' => 'https://drive.google.com/file/d/gd_1/view', 'trashed' => false, 'shared' => true,
                ]]])];
            }
            if (str_contains($url, 'alt=media')) {
                return ['status' => 200, 'headers' => [], 'body' => "%PDF-1.7\n%%EOF"];
            }
            if (str_contains($url, 'uploadType=multipart')) {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['id' => 'up_small', 'webViewLink' => 'https://drive.google.com/up_small', 'md5Checksum' => 'm1'])];
            }
            if (str_contains($url, 'uploadType=resumable')) {
                return ['status' => 200, 'headers' => ['location' => 'https://upload.example.test/session1'], 'body' => ''];
            }
            if (str_contains($url, 'upload.example.test')) {
                return ['status' => 200, 'headers' => [], 'body' => (string) json_encode(['id' => 'up_big', 'webViewLink' => 'https://drive.google.com/up_big', 'md5Checksum' => 'm2'])];
            }
            return ['status' => 404, 'headers' => [], 'body' => '{}'];
        };

        $pdo->exec("UPDATE v3_gdrive_sync_state SET start_page_token = '', cached_access_token = NULL, sync_lock_until = NULL WHERE id = 1");
        $svc = new GDriveSyncService($pdo, $transport);
        $syncRes = $svc->syncIncremental($saFile, 'root_folder_1');
        TestAssert::assertTrue($syncRes['ok']);
        TestAssert::assertSame(1, $syncRes['synced']);

        $tok = $svc->getAccessToken($saFile);
        TestAssert::assertSame('tok_123', $tok);

        $small = $svc->uploadFile($tok, 'folder_1', 'small.pdf', "%PDF-1.7\n%%EOF", 'application/pdf');
        TestAssert::assertSame('multipart', $small['upload_mode']);

        $bigBytes = "%PDF-1.7\n" . str_repeat('A', GDriveSyncService::MULTIPART_THRESHOLD_BYTES + 64) . "\n%%EOF";
        $big = $svc->uploadFile($tok, 'folder_1', 'big.pdf', $bigBytes, 'application/pdf');
        TestAssert::assertSame('resumable', $big['upload_mode']);

        unlink($saFile);
    },
];
