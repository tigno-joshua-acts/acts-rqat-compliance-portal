<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\InstrumentEngineService;
use App\Domain\InstrumentXlsxExporter;
use App\Domain\V4MigrationService;

return [
    'InstrumentExportFormatTest::testStyledChedEvaluationInstrumentXlsxAndPdfStructure' => static function (): void {
        $pdo = Database::pdo('test');
        (new V4MigrationService($pdo))->backfill();

        $engine = new InstrumentEngineService($pdo);
        $appId = (int) $pdo->query("SELECT application_id FROM applications WHERE program_code = 'BSCS' LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($appId > 0, 'BSCS application must exist');

        $rows = $engine->listInstrumentRows($appId);
        $ctx = $engine->listStreamlinedExportContext('BSCS');
        $rollup = [
            'program_code' => 'BSCS',
            'program_title' => 'Bachelor of Science in Computer Science',
            'stage' => 'GP',
            'overall_pct' => 55.0,
            'areas' => [
                'statutory_blockers' => ['pct' => 57.1],
                'part_1_general' => ['pct' => 60.0],
                'part_2_program' => ['pct' => 50.0],
                'capa_remediation' => ['pct' => 0.0],
            ],
        ];

        $exporter = new InstrumentXlsxExporter();
        $xlsx = tempnam(sys_get_temp_dir(), 'ched_exp_') . '.xlsx';
        $pdf = tempnam(sys_get_temp_dir(), 'ched_exp_') . '.pdf';

        try {
            $exporter->exportXlsx($rollup, $rows, $xlsx, $ctx['deliverables'], $ctx['by_section'], $ctx['findings_by_section']);
            TestAssert::assertTrue(is_file($xlsx) && filesize($xlsx) > 1000, 'Styled XLSX must be generated');

            $zip = new ZipArchive();
            TestAssert::assertTrue($zip->open($xlsx) === true, 'XLSX must open as ZIP');
            $styles = (string) $zip->getFromName('xl/styles.xml');
            $wb = (string) $zip->getFromName('xl/workbook.xml');
            $sheet1 = (string) $zip->getFromName('xl/worksheets/sheet1.xml');
            $drawing = (string) $zip->getFromName('xl/drawings/drawing1.xml');
            $hasImg1 = $zip->locateName('xl/media/image1.jpg') !== false;
            $hasImg2 = $zip->locateName('xl/media/image2.jpg') !== false;
            $zip->close();

            TestAssert::assertTrue($hasImg1 && $hasImg2, 'Both CHED and Bagong Pilipinas logos must be embedded in .xlsx');
            TestAssert::assertContains('CHED Seal', $drawing);
            TestAssert::assertContains('Bagong Pilipinas', $drawing);
            TestAssert::assertTrue(!str_contains($sheet1, 'IN PROGRESS'), 'Pending/Not Started sections must not show IN PROGRESS');

            TestAssert::assertContains('<styleSheet', $styles, 'Workbook must include xl/styles.xml');
            TestAssert::assertContains('CHED Evaluation Instrument', $wb, 'Sheet 1 must be CHED Evaluation Instrument');
            TestAssert::assertContains('COMMISSION ON HIGHER EDUCATION', $sheet1);
            TestAssert::assertContains('PART I: GENERAL REQUIREMENTS', $sheet1);
            TestAssert::assertContains('PART II: PROGRAM (CMO NO. 25, S. 2015)', $sheet1);
            TestAssert::assertContains('COMPLIED OR', $sheet1);
            TestAssert::assertContains('NOT COMPLIED', $sheet1);
            TestAssert::assertContains('ANALYSIS OF ACTUAL', $sheet1);
            TestAssert::assertContains('SITUATION/OBSERVATION', $sheet1);
            TestAssert::assertContains('Evaluated by:', $sheet1);
            TestAssert::assertContains('Conforme:', $sheet1);
            TestAssert::assertContains('orientation="landscape"', $sheet1);
            TestAssert::assertContains('LIBRARY (CMO NO. 22 S. 2021)', $sheet1);
            TestAssert::assertContains('GUIDANCE SERVICES (CMO No. 9, s. 2013)', $sheet1);

            $exporter->exportPdf($rollup, $rows, $pdf, $ctx['deliverables'], $ctx['by_section'], $ctx['findings_by_section']);
            TestAssert::assertTrue(is_file($pdf) && str_starts_with((string) file_get_contents($pdf), '%PDF-'), 'PDF export must produce valid %PDF- bytes');
        } finally {
            if (is_file($xlsx)) {
                unlink($xlsx);
            }
            if (is_file($pdf)) {
                unlink($pdf);
            }
        }
    },

    'InstrumentExportFormatTest::testPrintPreviewRouteRendersOfficialChedTemplate' => static function (): void {
        $pdo = Database::pdo('test');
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
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        (new V4MigrationService($pdo))->backfill();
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
