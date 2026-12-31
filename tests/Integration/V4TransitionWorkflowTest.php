<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4MigrationService;
use App\Domain\V4TrackerService;

return [
    'V4TransitionWorkflowTest::testGuidedTransitionsGuardsAndAntiSelfReview' => static function (): void {
        $pdo = Database::pdo('test');
        (new V4MigrationService($pdo))->backfill();

        $tracker = new V4TrackerService($pdo);
        $officers = $tracker->listActiveOfficers();
        $leadId = (int) $officers[0]['officer_id'];
        $reviewerId = (int) $officers[1]['officer_id'];
        $secId = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'FACULTY' LIMIT 1")->fetchColumn();

        $doc = $tracker->createDeliverable($reviewerId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Transition Guard Document',
            'lead_officer_id' => $leadId,
            'program_code' => 'BSCS',
            'section_id' => $secId,
        ]);
        $did = (int) $doc['deliverable_id'];
        $ver = (int) $doc['row_version'];

        // 1. Invalid jump: Not Started -> Finalized must fail with 422
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $reviewerId, $ver): void {
            $tracker->transitionDeliverable($did, $reviewerId, ['CHAIRPERSON'], [
                'row_version' => $ver,
                'target_status' => 'Finalized',
                'finalized_url' => 'https://drive.google.com/file/d/final/view',
            ]);
        }, 'Invalid status transition');

        // 2. Not Started -> Drafting
        $r1 = $tracker->transitionDeliverable($did, $leadId, ['PIC'], [
            'row_version' => $ver,
            'target_status' => 'Drafting',
        ]);
        TestAssert::assertSame('Drafting', $r1['deliverable']['v4_status']);
        $ver = (int) $r1['deliverable']['row_version'];

        // 3. Drafting -> For Review requires Working Folder URL for DOCUMENT
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $leadId, $ver): void {
            $tracker->transitionDeliverable($did, $leadId, ['PIC'], [
                'row_version' => $ver,
                'target_status' => 'For Review',
                'for_review_url' => '',
            ]);
        }, 'Working Folder');

        $r2 = $tracker->transitionDeliverable($did, $leadId, ['PIC'], [
            'row_version' => $ver,
            'target_status' => 'For Review',
            'for_review_url' => 'https://drive.google.com/drive/folders/review123',
        ]);
        TestAssert::assertSame('For Review', $r2['deliverable']['v4_status']);
        $ver = (int) $r2['deliverable']['row_version'];

        // 4. For Review -> Finalized: non-Steering PIC blocked (403)
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $leadId, $ver): void {
            $tracker->transitionDeliverable($did, $leadId, ['PIC'], [
                'row_version' => $ver,
                'target_status' => 'Finalized',
                'finalized_url' => 'https://drive.google.com/file/d/final/view',
            ]);
        }, 'Steering Committee');

        // 5. For Review -> Finalized: Lead PIC even with CHAIRPERSON role blocked by anti-self-review (403)
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $leadId, $ver): void {
            $tracker->transitionDeliverable($did, $leadId, ['CHAIRPERSON'], [
                'row_version' => $ver,
                'target_status' => 'Finalized',
                'finalized_url' => 'https://drive.google.com/file/d/final/view',
            ]);
        }, 'Anti-self-review');

        // 6. Reviewer (Steering Committee, not Lead PIC) can Return to Drafting with note
        $r3 = $tracker->transitionDeliverable($did, $reviewerId, ['CHAIRPERSON'], [
            'row_version' => $ver,
            'target_status' => 'Drafting',
            'transition_note' => 'Missing notarization stamp',
        ]);
        TestAssert::assertSame('Drafting', $r3['deliverable']['v4_status']);
        $ver = (int) $r3['deliverable']['row_version'];

        // Re-submit for review -> Reviewer Approves & Finalizes
        $r4 = $tracker->transitionDeliverable($did, $leadId, ['PIC'], [
            'row_version' => $ver,
            'target_status' => 'For Review',
            'for_review_url' => 'https://drive.google.com/drive/folders/review123',
        ]);
        $ver = (int) $r4['deliverable']['row_version'];

        $r5 = $tracker->transitionDeliverable($did, $reviewerId, ['CHAIRPERSON'], [
            'row_version' => $ver,
            'target_status' => 'Finalized',
            'finalized_url' => 'https://drive.google.com/file/d/final/view',
        ]);
        TestAssert::assertSame('Finalized', $r5['deliverable']['v4_status']);
    },
];
