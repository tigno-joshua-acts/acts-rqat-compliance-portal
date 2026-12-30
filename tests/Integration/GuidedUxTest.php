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

        $page = LayoutView::render('Home Guide', $guide, [
            'csrf_token' => 'tok',
            'full_name' => 'Test User',
            'step_up_age_seconds' => null,
        ]);
        TestAssert::assertContains('1. School Permits', $page);
        TestAssert::assertContains('3. CHED Checklist', $page);
        TestAssert::assertContains('7. Fix Findings', $page);
    },
];
