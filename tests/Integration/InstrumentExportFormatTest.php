<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4MigrationService;

return [
    'InstrumentExportFormatTest::testPrintPreviewRouteRendersOfficialChedTemplate' => static function (): void {
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        \App\Config\Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        \App\Domain\Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );
        \App\Domain\ExistingFindingsSeeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/existing_rqat_seed.json');
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        $v4Mig = new V4MigrationService($pdo);
        $v4Mig->backfill();
        $v4Mig->seedStreamlinedBaseline(dirname(__DIR__, 2) . '/scripts/fixtures/v4_streamlined_seed.json.gz');
        $ctrl = new \App\Http\V4PortalController($pdo);
        $session = [
            'officer_id' => 1,
            'full_name' => 'Test Chair',
            'roles' => ['CHAIRPERSON'],
            'csrf_token' => 'test-csrf',
        ];
        $html = $ctrl->renderPrintInstrument($session, 'BSCS');
        TestAssert::assertContains('COMMISSION ON HIGHER EDUCATION', $html);
        TestAssert::assertContains('NATIONAL CAPITAL REGION', $html);
        TestAssert::assertContains('PART I: GENERAL REQUIREMENTS', $html);
        TestAssert::assertContains('PART II: PROGRAM (CMO NO. 25, S. 2015)', $html);
        TestAssert::assertContains('/assets/ched-logo.jpg', $html);
        TestAssert::assertContains('/assets/bagong-pilipinas-logo.jpg', $html);
        TestAssert::assertContains('data-print-page', $html);
        TestAssert::assertTrue(!str_contains($html, 'Export .xlsx'), 'Print toolbar must not include Export .xlsx');
        TestAssert::assertTrue(!str_contains($html, 'Export .pdf'), 'Print toolbar must not include Export .pdf');
        TestAssert::assertTrue(!str_contains($html, 'ched-doc-desc'), 'Evaluation Tool print preview must not include requirement descriptions');
        TestAssert::assertContains('Additional Mathematics Requirement', $html);
        TestAssert::assertContains('DR. ARLENE R. CABALLERO', $html);
        TestAssert::assertContains('DR. REJAN L. TADEO', $html);
        TestAssert::assertTrue(!str_contains($html, 'MR. EDWARD D. BUSTILLOS'), 'BSCS signatories must not include MR. EDWARD D. BUSTILLOS');
        TestAssert::assertContains('Date: Dec. 10, 2026', $html);
        TestAssert::assertContains('data-print-paper', $html);
        TestAssert::assertContains('data-print-orientation', $html);
        TestAssert::assertContains('8.5&quot; x 11&quot;', $html);
        TestAssert::assertContains('8.5&quot; x 13&quot;', $html);
        TestAssert::assertContains('data-print-toggle="links"', $html);
        TestAssert::assertContains('data-print-toggle="status-tags"', $html);
        TestAssert::assertContains('data-print-toggle="basis"', $html);
        TestAssert::assertContains('data-print-toggle="remarks"', $html);
        TestAssert::assertContains('data-print-toggle="sigs"', $html);
        TestAssert::assertContains('ched-remarks-col', $html);

        $emcHtml = $ctrl->renderPrintInstrument($session, 'BSEMC');
        TestAssert::assertContains('CMO 02, S. 2014', $emcHtml);
        TestAssert::assertContains('MR. EDWARD D. BUSTILLOS', $emcHtml);
        TestAssert::assertContains('DR. REJAN L. TADEO', $emcHtml);
        TestAssert::assertTrue(!str_contains($emcHtml, 'DR. ARLENE R. CABALLERO'), 'BSEMC signatories must not include DR. ARLENE R. CABALLERO');
        TestAssert::assertTrue(!str_contains($emcHtml, 'Additional Mathematics Requirement'), 'BSEMC print preview must omit BSCS-only Additional Mathematics Requirement');

        $isHtml = $ctrl->renderPrintInstrument($session, 'BSIS');
        TestAssert::assertContains('DR. ARLENE R. CABALLERO', $isHtml);
        TestAssert::assertContains('MR. EDWARD D. BUSTILLOS', $isHtml);
        TestAssert::assertTrue(!str_contains($isHtml, 'DR. REJAN L. TADEO'), 'BSIS signatories must not include DR. REJAN L. TADEO');
    },

    'InstrumentExportFormatTest::testPrintTrackerRendersPersonalComplianceDirectiveAndChecklist' => static function (): void {
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        \App\Config\Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        \App\Domain\Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );
        \App\Domain\ExistingFindingsSeeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/existing_rqat_seed.json');
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        $v4Mig = new V4MigrationService($pdo);
        $v4Mig->backfill();
        $v4Mig->seedStreamlinedBaseline(dirname(__DIR__, 2) . '/scripts/fixtures/v4_streamlined_seed.json.gz');
        $pdo->exec("UPDATE v3_deliverables SET for_review_url = 'https://drive.google.com/drive/folders/test-rev-url', finalized_url = 'https://drive.google.com/drive/folders/test-fin-url' WHERE archived_at IS NULL LIMIT 1");
        $ctrl = new \App\Http\V4PortalController($pdo);
        $session = [
            'officer_id' => 1,
            'full_name' => 'Test Chair',
            'roles' => ['CHAIRPERSON'],
            'csrf_token' => 'test-csrf',
        ];
        $html = $ctrl->renderPrintTracker($session, ['officer_id' => 'ALL']);
        TestAssert::assertContains('ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL &amp; COLLEGES, INC.', $html);
        TestAssert::assertContains('ACTS-RQAT-FM-001', $html);
        TestAssert::assertContains('1. Document Classification, Assignment &amp; Regulatory Mapping', $html);
        TestAssert::assertContains('2. Granular Per-Requirement, Per-Task Remediation Checklist', $html);
        TestAssert::assertContains('3. Role-Based Verification &amp; Authorization', $html);
        TestAssert::assertContains('4. Revision History', $html);
        TestAssert::assertContains('Not Started (0.00)', $html);
        TestAssert::assertContains('Drafting (0.25)', $html);
        TestAssert::assertContains('For Review (0.50)', $html);
        TestAssert::assertContains('Finalized (1.00)', $html);
        TestAssert::assertContains('data-print-page', $html);
        TestAssert::assertContains('data-toggle-desc', $html);
        TestAssert::assertContains('pchk-req-desc', $html);
        TestAssert::assertContains('ched-drive-link', $html);
        TestAssert::assertContains('data-print-paper', $html);
        TestAssert::assertContains('data-print-orientation', $html);
        TestAssert::assertContains('data-print-toggle="links"', $html);
        TestAssert::assertContains('data-print-toggle="remarks"', $html);
        TestAssert::assertContains('data-print-toggle="signoff"', $html);
        TestAssert::assertContains('pchk-remarks-col', $html);
        TestAssert::assertContains('pchk-signoff-section', $html);
        TestAssert::assertTrue(!str_contains($html, '&amp;bull;') && !str_contains($html, '&amp;mdash;'), 'Personal checklist must not double-escape HTML entities');
        TestAssert::assertTrue(!str_contains($html, 'ISO '), 'Personal checklist must remain zero-ISO compliant');
    },
];
