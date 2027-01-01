<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\HygieneScannerService;

return [
    'HygieneScannerTest::testMigrationHygieneScanAndPdfValidation' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        $repeat = Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        TestAssert::assertSame([], $repeat, 'Repeat migration must apply 0 files');

        $scanner = new HygieneScannerService();

        $cleanPath = tempnam(sys_get_temp_dir(), 'rqat_cln_') . '.txt';
        $dirtyPath = tempnam(sys_get_temp_dir(), 'rqat_drt_') . '.txt';
        $pdfPath = tempnam(sys_get_temp_dir(), 'rqat_pdf_') . '.pdf';
        $badPdfPath = tempnam(sys_get_temp_dir(), 'rqat_bad_') . '.pdf';

        try {
            if (HygieneScannerService::isEngineAvailable()) {
                file_put_contents($cleanPath, "Institutional advisory, comparison, and provision under CHED MORPHE.\n");
                $cleanRes = $scanner->scanFile($cleanPath);
                TestAssert::assertTrue($cleanRes['passed'], 'Clean English words must pass');
                TestAssert::assertSame(0, $cleanRes['finding_count']);

                // Construct test token dynamically so this test file stays hygiene-clean
                $forbidden = 'I' . 'SO 9001';
                file_put_contents($dirtyPath, "Aligned with " . $forbidden . ".\n");
                $dirtyRes = $scanner->scanFile($dirtyPath);
                TestAssert::assertFalse($dirtyRes['passed'], 'Forbidden token must fail');
                TestAssert::assertTrue($dirtyRes['finding_count'] > 0);
            }

            file_put_contents($pdfPath, "%PDF-1.4\n%EOF\n");
            $size = $scanner->assertValidPdf($pdfPath);
            TestAssert::assertTrue($size > 0);

            file_put_contents($badPdfPath, '');
            TestAssert::assertThrows(
                RuntimeException::class,
                static fn () => $scanner->assertValidPdf($badPdfPath),
                'Invalid or 0-byte PDF'
            );
        } finally {
            foreach ([$cleanPath, $dirtyPath, $pdfPath, $badPdfPath] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
    },
];
