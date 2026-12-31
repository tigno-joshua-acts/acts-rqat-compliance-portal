<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4DashboardService;
use App\Domain\V4EvaluationService;
use App\Domain\V4MigrationService;
use App\Domain\V4TrackerService;
use App\Http\V4PortalController;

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

    'V4FindingsAndCommentsTest::testArchiveRestoreAndDeleteFindings' => static function (): void {
        $pdo = Database::pdo('test');
        \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        (new V4MigrationService($pdo))->backfill();

        $chairId = (int) $pdo->query("SELECT officer_id FROM officers WHERE full_name = 'YAMSON, ROCLYN' LIMIT 1")->fetchColumn();
        $picId = (int) $pdo->query("SELECT officer_id FROM officers WHERE full_name <> 'YAMSON, ROCLYN' LIMIT 1")->fetchColumn();
        $row = $pdo->query(
            'SELECT m.deliverable_id, m.program_code, m.section_id
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE d.archived_at IS NULL LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        $did = (int) $row['deliverable_id'];
        $prog = (string) $row['program_code'];
        $secId = (int) $row['section_id'];

        $tracker = new V4TrackerService($pdo);
        $eval = new V4EvaluationService($pdo);
        $finding = $tracker->addComment($did, $chairId, 'Review Insight', 'Temporary RQAT finding to archive/delete', ['CHAIRPERSON']);
        $fid = (int) $finding['comment_id'];

        // 1. Non-steering PIC cannot archive or delete
        TestAssert::assertThrows(\RuntimeException::class, static function () use ($tracker, $fid, $picId): void {
            $tracker->archiveComment($fid, $picId, ['PIC'], 'archive');
        }, 'Only Steering Committee');
        TestAssert::assertThrows(\RuntimeException::class, static function () use ($tracker, $fid, $picId): void {
            $tracker->deleteComment($fid, $picId, ['PIC']);
        }, 'Only Steering Committee');

        // 2. Archive hides from default workbench, visible with showArchived=true
        $archived = $tracker->archiveComment($fid, $chairId, ['CHAIRPERSON'], 'archive');
        TestAssert::assertTrue(!empty($archived['archived_at']), 'Archived finding must have archived_at');

        $wbDefault = $eval->getCriterionWorkbench($prog, $secId, $chairId, ['CHAIRPERSON'], 'evaluation', false);
        $idsDefault = array_map(static fn (array $f): int => (int) $f['comment_id'], $wbDefault['pinned_findings']);
        TestAssert::assertTrue(!in_array($fid, $idsDefault, true), 'Archived finding must be hidden by default');

        $wbWithArch = $eval->getCriterionWorkbench($prog, $secId, $chairId, ['CHAIRPERSON'], 'evaluation', true);
        $idsWithArch = array_map(static fn (array $f): int => (int) $f['comment_id'], $wbWithArch['pinned_findings']);
        TestAssert::assertTrue(in_array($fid, $idsWithArch, true), 'Archived finding must appear when showArchived=true');

        // 3. Restore brings it back
        $restored = $tracker->archiveComment($fid, $chairId, ['CHAIRPERSON'], 'restore');
        TestAssert::assertTrue(empty($restored['archived_at']), 'Restored finding must clear archived_at');

        // 4. Delete removes row permanently
        $delRes = $tracker->deleteComment($fid, $chairId, ['CHAIRPERSON']);
        TestAssert::assertTrue((bool) ($delRes['deleted'] ?? false), 'deleteComment must confirm deletion');
        $cnt = (int) $pdo->query("SELECT COUNT(*) FROM v4_deliverable_comments WHERE comment_id = $fid")->fetchColumn();
        TestAssert::assertSame(0, $cnt, 'Deleted finding must no longer exist in DB');
    },
    'V4FindingsAndCommentsTest::testCriterionWorkbenchAttachesFindingsAndCommentsToEachDeliverable' => static function (): void {
        $pdo = Database::pdo('test');
        (new V4MigrationService($pdo))->backfill();
        $tracker = new V4TrackerService($pdo);
        $chairId = (int) $tracker->listActiveOfficers()[0]['officer_id'];

        $secRow = $pdo->query(
            'SELECT m.program_code, m.section_id, COUNT(*) AS cnt
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE d.archived_at IS NULL
             GROUP BY m.program_code, m.section_id
             HAVING cnt >= 2
             LIMIT 1'
        )->fetch(PDO::FETCH_ASSOC);
        TestAssert::assertTrue(is_array($secRow), 'Need a criterion with at least 2 deliverables');
        $prog = (string) $secRow['program_code'];
        $secId = (int) $secRow['section_id'];

        $dStmt = $pdo->prepare(
            'SELECT m.deliverable_id FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE m.program_code = ? AND m.section_id = ? AND d.archived_at IS NULL
             ORDER BY m.deliverable_id ASC LIMIT 2'
        );
        $dStmt->execute([$prog, $secId]);
        $dids = $dStmt->fetchAll(PDO::FETCH_COLUMN);
        $d1 = (int) $dids[0];
        $d2 = (int) $dids[1];

        $tracker = new V4TrackerService($pdo);
        $findingBody = 'UNIQUE_DELIV_FINDING_' . uniqid('', true);
        $noteBody = 'UNIQUE_DELIV_NOTE_' . uniqid('', true);
        $auditBody = 'UNIQUE_DELIV_AUDIT_' . uniqid('', true);
        $tracker->addComment($d1, $chairId, 'Review Insight', $findingBody, ['CHAIRPERSON']);
        $tracker->addComment($d1, $chairId, 'Progress Note', $noteBody, ['CHAIRPERSON']);
        $pdo->prepare('INSERT INTO v4_deliverable_comments (deliverable_id, officer_id, tag, body) VALUES (?, ?, ?, ?)')
            ->execute([$d1, $chairId, 'System Audit', $auditBody]);

        $ctrl = new V4PortalController($pdo);
        $html = $ctrl->showCriterionWorkbench([
            'officer_id' => $chairId,
            'full_name' => 'Chair Tester',
            'roles' => ['CHAIRPERSON'],
            'csrf_token' => 'test-csrf',
        ], ['program' => $prog, 'section_id' => (string) $secId]);

        TestAssert::assertContains('data-crit-expand="deliv-ctx-' . $d1 . '"', $html, 'Deliverable row should have expand toggle');
        TestAssert::assertContains('id="deliv-ctx-' . $d1 . '"', $html, 'Deliverable should have nested drawer row');
        TestAssert::assertContains('<h2>Evaluator Observations</h2>', $html, 'Evaluator Observations card must remain');
        TestAssert::assertTrue(!str_contains($html, '<h2>Pinned Steering Committee Findings</h2>'), 'Retired area-wide Pinned Findings card must be removed');
        TestAssert::assertTrue(!str_contains($html, '<h2>Area Comments &amp; Activity Stream</h2>'), 'Retired area-wide Comments card must be removed');

        $pos1 = strpos($html, 'id="deliv-ctx-' . $d1 . '"');
        $pos2 = strpos($html, 'id="deliv-ctx-' . $d2 . '"');
        TestAssert::assertTrue($pos1 !== false && $pos2 !== false, 'Both deliverable drawers must exist');
        $end1 = strpos($html, '</tr>', $pos1);
        $drawer1 = substr($html, $pos1, ($end1 !== false ? $end1 - $pos1 : 8000));
        $end2 = strpos($html, '</tr>', $pos2);
        $drawer2 = substr($html, $pos2, ($end2 !== false ? $end2 - $pos2 : 8000));

        TestAssert::assertContains($findingBody, $drawer1, 'Attached finding must render inside deliverable 1 drawer');
        TestAssert::assertContains($noteBody, $drawer1, 'Attached note must render inside deliverable 1 drawer');
        TestAssert::assertContains($auditBody, $drawer1, 'Attached audit entry must render inside deliverable 1 drawer');
        TestAssert::assertContains('data-comment-kind="audit" hidden', $drawer1, 'Audit logs must be hidden by default');
        TestAssert::assertContains('class="filter-pill is-active" data-filter-val="note"', $drawer1, 'Notes filter pill must be active by default');
        TestAssert::assertContains('data-filter-target="deliv-findings-' . $d1 . '"', $drawer1, 'Drawer 1 must have per-requirement findings filter pills');
        TestAssert::assertContains('data-filter-target="deliv-comments-' . $d1 . '"', $drawer1, 'Drawer 1 must have per-requirement comments filter pills');
        TestAssert::assertContains('insights-feed-scroll', $drawer1, 'Drawer 1 must use scrollable feed for large sets');
        TestAssert::assertContains('name="deliverable_id" value="' . $d1 . '"', $drawer1, 'Drawer 1 must include pre-targeted composer');
        TestAssert::assertTrue(!str_contains($drawer2, $findingBody), 'Deliverable 1 finding must not leak into deliverable 2 drawer');
    },
];
