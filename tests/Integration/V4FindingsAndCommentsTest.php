<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4DashboardService;
use App\Domain\V4EvaluationService;
use App\Domain\V4MigrationService;
use App\Domain\V4TrackerService;

return [
    'V4FindingsAndCommentsTest::testSeparationRbacAndResolveReopenLifecycle' => static function (): void {
        $pdo = Database::pdo('test');
        (new V4MigrationService($pdo))->backfill();

        $tracker = new V4TrackerService($pdo);
        $eval = new V4EvaluationService($pdo);
        $dash = new V4DashboardService($pdo);

        $officers = $tracker->listActiveOfficers();
        $chairId = (int) $officers[0]['officer_id'];
        $secFac = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'FACULTY' LIMIT 1")->fetchColumn();

        $created = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Findings Lifecycle Artifact',
            'lead_officer_id' => $chairId,
            'program_code' => 'BSCS',
            'section_id' => $secFac,
        ]);
        $did = (int) $created['deliverable_id'];

        // 1. Non-steering PIC cannot post Review Insight or Blocker / Issue
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $chairId): void {
            $tracker->addComment($did, $chairId, 'Blocker / Issue', 'Unauthorized blocker', ['PIC']);
        }, 'Steering Committee');

        // 2. PIC can post Progress Note; CHAIRPERSON posts Blocker / Issue
        $note = $tracker->addComment($did, $chairId, 'Progress Note', 'Drafting section 2', ['PIC']);
        $blocker = $tracker->addComment($did, $chairId, 'Blocker / Issue', 'Missing notarized affidavit', ['CHAIRPERSON']);
        $blockerId = (int) $blocker['comment_id'];

        // 3. Workbench separates pinned_findings from comments (no duplicate)
        $wb = $eval->getCriterionWorkbench('BSCS', $secFac, $chairId, ['CHAIRPERSON'], 'evaluation');
        $findingIds = array_map(static fn (array $f): int => (int) $f['comment_id'], $wb['pinned_findings']);
        $commentIds = array_map(static fn (array $c): int => (int) $c['comment_id'], $wb['comments']);

        TestAssert::assertTrue(in_array($blockerId, $findingIds, true), 'Blocker must appear in pinned_findings');
        TestAssert::assertTrue(!in_array($blockerId, $commentIds, true), 'Blocker must NOT duplicate into comments stream');
        TestAssert::assertTrue(in_array((int) $note['comment_id'], $commentIds, true), 'Progress Note must appear in comments stream');
        TestAssert::assertTrue(!in_array((int) $note['comment_id'], $findingIds, true), 'Progress Note must NOT appear in pinned_findings');

        // 4. Non-steering PIC cannot resolve a finding
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $blockerId, $chairId): void {
            $tracker->resolveComment($blockerId, $chairId, ['PIC'], 'resolve', 'Done');
        }, 'Steering Committee');

        $beforeBlockers = (int) $dash->getDashboardData($chairId, ['CHAIRPERSON'])['overseer_attention']['blockers'];

        // 5. CHAIRPERSON resolves the finding -> open_blockers drops & finding marked resolved
        $resolved = $tracker->resolveComment($blockerId, $chairId, ['CHAIRPERSON'], 'resolve', 'Notarized copy uploaded');
        TestAssert::assertTrue(!empty($resolved['resolved_at']), 'resolved_at must be populated');
        TestAssert::assertSame('Notarized copy uploaded', (string) ($resolved['resolution_note'] ?? ''));

        $afterBlockers = (int) $dash->getDashboardData($chairId, ['CHAIRPERSON'])['overseer_attention']['blockers'];
        TestAssert::assertSame($beforeBlockers - 1, $afterBlockers, 'Resolving blocker must decrement open_blockers KPI');

        $wbResolved = $eval->getCriterionWorkbench('BSCS', $secFac, $chairId, ['CHAIRPERSON'], 'evaluation');
        TestAssert::assertSame(0, (int) $wbResolved['open_findings_count']);
        TestAssert::assertTrue((int) $wbResolved['resolved_findings_count'] >= 1);

        // 6. CHAIRPERSON reopens the finding -> resolved_at cleared
        $reopened = $tracker->resolveComment($blockerId, $chairId, ['CHAIRPERSON'], 'reopen', '');
        TestAssert::assertTrue(empty($reopened['resolved_at']), 'Reopening must clear resolved_at');
        $wbReopened = $eval->getCriterionWorkbench('BSCS', $secFac, $chairId, ['CHAIRPERSON'], 'evaluation');
        TestAssert::assertSame(1, (int) $wbReopened['open_findings_count']);

        $dashData = $dash->getDashboardData($chairId, ['CHAIRPERSON']);
        TestAssert::assertTrue(count($dashData['insights_feed']) <= 20, 'Dashboard insights_feed must be capped at 20');
        TestAssert::assertTrue(array_key_exists('resolved_at', $dashData['insights_feed'][0]), 'insights_feed items must expose resolved_at');
    },

    'V4FindingsAndCommentsTest::testStandardizesChedRqatRemarksAsReviewInsight' => static function (): void {
        $pdo = Database::pdo('test');
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        (new V4MigrationService($pdo))->backfill();

        $chairId = (int) $pdo->query("SELECT officer_id FROM officers WHERE full_name = 'YAMSON, ROCLYN' LIMIT 1")->fetchColumn();
        $did = (int) $pdo->query('SELECT deliverable_id FROM v3_deliverables WHERE archived_at IS NULL LIMIT 1')->fetchColumn();

        $tracker = new V4TrackerService($pdo);
        $chedRemark = $tracker->addComment($did, $chairId, 'Blocker / Issue', '[CHED-NCR BSCS Eval Tool • Row 10] Observation: Missing proof.', ['CHAIRPERSON']);
        $manualBlocker = $tracker->addComment($did, $chairId, 'Blocker / Issue', 'Manual blocking issue from QA.', ['CHAIRPERSON']);

        $res = (new V4MigrationService($pdo))->backfill();
        TestAssert::assertTrue(($res['rqat_remarks_standardized'] ?? 0) >= 1, 'Backfill must standardize CHED RQAT remarks to Review Insight');

        $tagStmt = $pdo->prepare('SELECT tag FROM v4_deliverable_comments WHERE comment_id = ?');
        $tagStmt->execute([(int) $chedRemark['comment_id']]);
        TestAssert::assertSame('Review Insight', (string) $tagStmt->fetchColumn(), 'CHED RQAT remark must be standardized as Review Insight');

        $tagStmt->execute([(int) $manualBlocker['comment_id']]);
        TestAssert::assertSame('Blocker / Issue', (string) $tagStmt->fetchColumn(), 'Manual Blocker / Issue must remain Blocker / Issue');
    },
];
