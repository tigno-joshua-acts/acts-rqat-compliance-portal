<?php

declare(strict_types=1);

use App\Http\LayoutView;

return [
    'GuidedUxTest::testCaseStepBarScreenGuideAndPlainEnglishNav' => static function (): void {
        $guide = LayoutView::screenGuide(
            'Check School Permits',
            'Upload and verify your SEC registration, lease or title, occupancy permit, and President signatory.',
            'Next Step: Add a Program',
            '/applications'
        );
        TestAssert::assertContains('Screen Guide:', $guide);
        TestAssert::assertContains('Next Step: Add a Program', $guide);

        $bar = LayoutView::caseStepBar(1, 3);
        TestAssert::assertContains('case-step-active', $bar);
        TestAssert::assertContains('/instrument?application_id=1', $bar);
        TestAssert::assertContains('/capa?application_id=1', $bar);

        $_SERVER['REQUEST_URI'] = '/tracker';
        $page = LayoutView::render('Per-Person Tracker', $guide, [
            'csrf_token' => 'tok',
            'full_name' => 'Test User',
            'roles' => ['CHAIRPERSON'],
            'step_up_age_seconds' => null,
        ]);
        TestAssert::assertContains('Dashboard', $page);
        TestAssert::assertContains('Per-Person Tracker', $page);
        TestAssert::assertContains('Evaluation Tool', $page);
        TestAssert::assertContains('Officer Roster', $page);
        TestAssert::assertContains('sidebar-active', $page);
        TestAssert::assertContains('aria-current="page"', $page);
        TestAssert::assertContains('active-viewers-bar', $page);
    },
];
