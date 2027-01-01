<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\EvaluationService;
use App\Domain\MigrationService;
use App\Domain\TrackerService;
use App\Http\PortalController;

return [
    'BinderToolkitTest::testPerProgramBinderTrackingAndPrintToolkit' => static function (): void {
        $pdo = Database::pdo('test');
        (new MigrationService($pdo))->backfill();

        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $officers = $tracker->listActiveOfficers();
        $officerId = (int) $officers[0]['officer_id'];
        $secApp = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'APPLICATION' LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($secApp > 0, 'APPLICATION section must exist');

        // Pick a deliverable mapped to BSCS, BSEMC, BSIS (or create one with ALL)
        $created = $tracker->createDeliverable($officerId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Binder Kit Multi-Program Exhibit',
            'requirement_description' => 'Signed exhibit printed in triplicate for BSCS, BSEMC, BSIS Part I binders.',
            'lead_officer_id' => $officerId,
            'program_code' => 'INSTITUTIONAL',
            'section_id' => $secApp,
        ]);
        $did = (int) $created['deliverable_id'];
        $pdo->prepare("UPDATE v3_deliverables SET finalized_url = 'https://drive.google.com/drive/folders/1AbCdEfGhIjKlMnOpQrStUvWxYz?usp=sharing' WHERE deliverable_id = :id")
            ->execute(['id' => $did]);

        // Invalid program code must reject
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $officerId): void {
            $tracker->setBinderCheck($did, 'ALL', true, $officerId);
        }, 'Program code');

        // Mark In Binder for BSCS only
        $resBscs = $tracker->setBinderCheck($did, 'BSCS', true, $officerId);
        TestAssert::assertTrue((bool) $resBscs['in_binder'], 'BSCS binder check must be true');

        // Verify BSCS is in_binder=1 while BSEMC and BSIS remain in_binder=0
        $wbBscs = $eval->getCriterionWorkbench('BSCS', $secApp, $officerId, ['CHAIRPERSON'], 'evaluation', false);
        $wbBsemc = $eval->getCriterionWorkbench('BSEMC', $secApp, $officerId, ['CHAIRPERSON'], 'evaluation', false);
        $rowBscs = array_values(array_filter($wbBscs['tasks'], static fn (array $r): bool => (int) $r['deliverable_id'] === $did));
        $rowBsemc = array_values(array_filter($wbBsemc['tasks'], static fn (array $r): bool => (int) $r['deliverable_id'] === $did));
        TestAssert::assertSame(1, (int) ($rowBscs[0]['in_binder'] ?? 0), 'BSCS must show in_binder=1');
        TestAssert::assertSame(0, (int) ($rowBsemc[0]['in_binder'] ?? 0), 'BSEMC must remain in_binder=0');

        // Toggle off for BSCS
        $resOff = $tracker->setBinderCheck($did, 'BSCS', false, $officerId);
        TestAssert::assertFalse((bool) $resOff['in_binder'], 'BSCS binder check must toggle back to false');

        // Mark back on for print toolkit filter verification
        $tracker->setBinderCheck($did, 'BSCS', true, $officerId);

        $ctrl = new PortalController($pdo);
        $session = [
            'officer_id' => $officerId,
            'full_name' => 'Chair Tester',
            'roles' => ['CHAIRPERSON'],
            'csrf_token' => 'test-csrf',
        ];

        $printHtml = $ctrl->renderBinderToolkit($session, ['program' => 'BSCS', 'part' => 'PART_I']);
        TestAssert::assertContains('Physical Printing Toolkit', $printHtml, 'Must render Physical Printing Toolkit');
        TestAssert::assertContains('Part I: General Requirements', $printHtml, 'Must render Part I binder title');
        TestAssert::assertContains('Master Binder Table of Contents', $printHtml, 'Must render Master Binder TOC');
        TestAssert::assertContains('binder-section-title-page', $printHtml, 'Each section must have its own dedicated title page');
        TestAssert::assertContains('Section Table of Contents', $printHtml, 'Each section must have its own Table of Contents page');
        TestAssert::assertFalse(str_contains($printHtml, '&amp;bull;') || str_contains($printHtml, '&amp;mdash;'), 'Binder kit must not double-escape HTML entities');
        TestAssert::assertContains('Binder Spine Labels', $printHtml, 'Must render 2-inch and 3-inch spine labels');
        TestAssert::assertContains('Divider Tab Strips', $printHtml, 'Must render cut-out divider tab strips');
        TestAssert::assertContains('Binder Kit Multi-Program Exhibit', $printHtml, 'Must include deliverable in BSCS Part I binder');
        TestAssert::assertContains('data-print-toggle="tabs"', $printHtml, 'Must include Divider Tabs toggle in customize popover');
        TestAssert::assertContains('data-print-toggle="qr"', $printHtml, 'Must include QR Codes toggle in customize popover');
        TestAssert::assertContains('data-print-toggle="in-binder"', $printHtml, 'Must include In Binder column toggle in customize popover');
        TestAssert::assertContains('binder-inbinder-col', $printHtml, 'Must tag In Binder cells with binder-inbinder-col for toggling');
        TestAssert::assertContains('binder-req-title', $printHtml, 'Must render requirement title with prominent binder-req-title class');
        TestAssert::assertContains('Official Record QR Code', $printHtml, 'Must render inline SVG QR code for official record link');
        TestAssert::assertFalse(str_contains($printHtml, 'style="width:24px"'), 'Binder tables must use data-driven percentage widths rather than hardcoded px widths');
        TestAssert::assertTrue((bool) preg_match('/<th[^>]*data-base-width="\d+(?:\.\d+)?"/', $printHtml), 'Binder tables must apply computed percentage column widths');
        TestAssert::assertContains('data-binder-primary-col', $printHtml, 'Primary narrative/criterion columns must be marked data-binder-primary-col');
        if (preg_match('/data-binder-primary-col="1" data-base-width="(\d+(?:\.\d+)?)"/', $printHtml, $m)) {
            TestAssert::assertTrue((float) $m[1] >= 48.0, 'Master TOC Part -> Area -> Criterion column must get >= 48% width, got ' . $m[1] . '%');
        }

        $missingHtml = $ctrl->renderBinderToolkit($session, ['program' => 'BSCS', 'part' => 'PART_I', 'binder_filter' => 'missing']);
        TestAssert::assertFalse(str_contains($missingHtml, 'Binder Kit Multi-Program Exhibit'), 'Missing filter must exclude items already in BSCS binder');

        $evalHtml = $ctrl->showEvaluationTool($session, ['program' => 'BSCS']);
        TestAssert::assertContains('/binder-kit/print?program=BSCS', $evalHtml, 'Evaluation tool must link to Physical Binder Kit');
        TestAssert::assertContains('data-binder-check=', $evalHtml, 'Evaluation tool expanded rows must include In Binder toggle');

        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        TestAssert::assertFalse(str_contains($css, '@page { size: 11in 8.5in'), 'Global app.css must not hardcode landscape @page size');
        TestAssert::assertContains('@page folio-portrait { size: 8.5in 13in; margin: 10mm; }', $css, 'app.css must define CSP-safe @page folio-portrait rule');
        TestAssert::assertContains('is-paper-folio is-orient-portrait', $printHtml, 'Binder kit must default to portrait Folio sheet classes');
    },
];
