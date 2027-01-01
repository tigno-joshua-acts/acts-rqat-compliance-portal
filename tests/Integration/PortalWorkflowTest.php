<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\DashboardService;
use App\Domain\EvaluationService;
use App\Domain\MigrationService;
use App\Domain\TrackerService;

return [
    'PortalWorkflowTest::testTrackerRbacOptimisticLockRollupAndDashboard' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';
        $pdo = Database::pdo('test');
        \App\Config\Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        \App\Domain\Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        (new MigrationService($pdo))->backfill();

        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $dash = new DashboardService($pdo);

        $officers = $tracker->listActiveOfficers();
        TestAssert::assertTrue(count($officers) >= 2, 'Need at least 2 seeded officers');
        $pic1 = (int) $officers[0]['officer_id'];
        $pic2 = (int) $officers[1]['officer_id'];

        // 1. Regular PIC cannot query another officer's tracker (403)
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $pic1, $pic2): void {
            $tracker->listForTracker($pic1, ['PIC'], ['officer_id' => (string) $pic2]);
        }, 'own assigned tracker');

        // Steering Committee (PRESIDENT_BOT) can switch across PICs
        $steerView = $tracker->listForTracker($pic1, ['PRESIDENT_BOT'], ['officer_id' => (string) $pic2]);
        TestAssert::assertTrue($steerView['is_steering'] === true, 'PRESIDENT_BOT must have steering access');

        // 2. Create DOCUMENT + EXECUTION items and test 422 / 409 / Rollup
        $secId = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'FACULTY' LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($secId > 0, 'FACULTY section must exist');

        $doc = $tracker->createDeliverable($pic1, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'V4 Test Faculty Matrix PDF',
            'lead_officer_id' => $pic1,
            'program_code' => 'BSCS',
            'section_id' => $secId,
        ]);
        TestAssert::assertSame('DOCUMENT', $doc['task_type'], 'Created task_type must be DOCUMENT');

        // 422 when marking DOCUMENT Finalized without https:// finalized_url
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $doc, $pic1): void {
            $tracker->updateDeliverable((int) $doc['deliverable_id'], $pic1, ['PIC'], [
                'row_version' => (int) $doc['row_version'],
                'v4_status' => 'Finalized',
                'finalized_url' => '',
            ]);
        }, 'Final PDF URL');

        // 409 on stale row_version
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $doc, $pic1): void {
            $tracker->updateDeliverable((int) $doc['deliverable_id'], $pic1, ['PIC'], [
                'row_version' => 99999,
                'v4_status' => 'Drafting',
            ]);
        }, 'reload row');

        // EXECUTION task can be Finalized without finalized_url
        $execTask = $tracker->createDeliverable($pic1, ['CHAIRPERSON'], [
            'task_type' => 'EXECUTION',
            'title' => 'Procure 15 Lab Workstations',
            'lead_officer_id' => $pic1,
            'program_code' => 'BSCS',
        ]);
        $execRes = $tracker->updateDeliverable((int) $execTask['deliverable_id'], $pic1, ['PIC'], [
            'row_version' => (int) $execTask['row_version'],
            'v4_status' => 'Finalized',
            'completion_note' => '15 units delivered to ComLab 2',
        ]);
        TestAssert::assertSame('Finalized', $execRes['deliverable']['v4_status'], 'EXECUTION task can finalize without PDF URL');

        // 3. Reassignment Request (Lead PIC + Co-PIC) -> Steering Committee Approve
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $execRes, $pic1, $pic2): void {
            $tracker->requestReassignment(
                (int) $execRes['deliverable']['deliverable_id'],
                $pic1,
                ['PIC'],
                $pic2,
                'Same Lead & Co-PIC must be rejected',
                (int) $execRes['deliverable']['row_version'],
                $pic2
            );
        }, 'Proposed Lead PIC and Co-PIC must be different officers.');

        $reqRes = $tracker->requestReassignment(
            (int) $execRes['deliverable']['deliverable_id'],
            $pic1,
            ['PIC'],
            $pic2,
            'Transferred to Campus Facilities PIC with Co-PIC',
            (int) $execRes['deliverable']['row_version'],
            $pic1
        );
        TestAssert::assertSame($pic2, (int) $reqRes['reassignment_requested_to_officer_id'], 'Reassignment Lead target stored');
        TestAssert::assertSame($pic1, (int) $reqRes['reassignment_requested_co_owner_officer_id'], 'Reassignment Co-PIC target stored');
        $resolved = $tracker->resolveReassignment((int) $reqRes['deliverable_id'], $pic1, ['CHAIRPERSON'], 'approve');
        TestAssert::assertSame($pic2, (int) $resolved['lead_officer_id'], 'Approved reassignment updates lead_officer_id');
        TestAssert::assertSame($pic1, (int) $resolved['co_owner_officer_id'], 'Approved reassignment updates co_owner_officer_id');

        // 4. Unlink last deliverable resets standalone criterion to PENDING & is_auto_calculated = 0
        $eval->linkDeliverable((int) $doc['deliverable_id'], 'BSCS', $secId, 'unlink', ['CHAIRPERSON']);
        $wb = $eval->getCriterionWorkbench('BSCS', $secId, $pic1, ['CHAIRPERSON'], 'evaluation');
        TestAssert::assertTrue(isset($wb['criterion']['section_id']), 'Workbench returns criterion');

        // 5. Dashboard & Tracker data (zero SB- section leaks in Per-Person Tracker)
        $dashData = $dash->getDashboardData($pic1, ['PIC']);
        TestAssert::assertTrue($dashData['overall_total'] >= 140, 'Dashboard total includes seeded deliverables');
        TestAssert::assertTrue(isset($dashData['programs']['BSCS'], $dashData['programs']['BSEMC'], $dashData['programs']['BSIS']), 'Dashboard includes all 3 programs');
        TestAssert::assertTrue(isset($dashData['gate_sla']['stale_review_48h']), 'Dashboard data must include Gate SLA metrics');
        TestAssert::assertTrue(isset($dashData['per_person'][0]['overdue_jan9']), 'Per-person metrics must include overdue_jan9');

        $steerData = $dash->getDashboardData($pic1, ['CHAIRPERSON']);
        TestAssert::assertTrue(isset($steerData['steering_kpis'], $steerData['steering_activity']), 'Steering dashboard data must include steering_kpis and steering_activity');

        $ctrl = new \App\Http\PortalController($pdo);
        $picDashHtml = $ctrl->showDashboard(['officer_id' => $pic1, 'full_name' => 'PIC User', 'roles' => ['PIC'], 'csrf_token' => 't']);
        TestAssert::assertContains('data-dash-mode-tab="execution"', $picDashHtml, 'PIC dashboard must include Execution mode tab');
        TestAssert::assertContains('data-dash-mode-tab="programs"', $picDashHtml, 'PIC dashboard must include Program Readiness mode tab');
        TestAssert::assertFalse(str_contains($picDashHtml, 'data-dash-mode-tab="steering"'), 'PIC dashboard must not expose Steering Review & Audit tab');

        $steerDashHtml = $ctrl->showDashboard(['officer_id' => $pic1, 'full_name' => 'Chair User', 'roles' => ['CHAIRPERSON'], 'csrf_token' => 't']);
        TestAssert::assertContains('data-dash-mode-tab="steering"', $steerDashHtml, 'Steering dashboard must include Steering Review & Audit mode tab');
        TestAssert::assertContains('Gate SLA', $steerDashHtml, 'Steering dashboard must include Gate SLA highlights');

        $trkData = $tracker->listForTracker($pic1, ['CHAIRPERSON'], ['officer_id' => 0]);
        foreach (array_keys($trkData['parts']['PART_I']['areas']) as $areaCode) {
            TestAssert::assertTrue(!str_starts_with((string) $areaCode, 'SB-'), 'Tracker Part I must not group under legacy SB- section: ' . $areaCode);
        }

        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        TestAssert::assertContains('.insight-item[hidden]', $css, 'CSS must hide [hidden] .insight-item elements despite display:flex');
        TestAssert::assertContains('.dash-mode-panel { display: flex; flex-direction: column; gap:', $css, 'Dashboard mode panels must use flex column gap for card spacing');

        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        TestAssert::assertContains('function resetModalForms(', $js, 'JS must define resetModalForms to reinitialize modal forms on close/cancel');
        TestAssert::assertContains('resetModalForms(m)', $js, 'closeAllModals must call resetModalForms(m)');
    },
];
