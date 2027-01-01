<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\DashboardService;
use App\Domain\EvaluationService;
use App\Domain\MigrationService;
use App\Domain\TrackerService;

return [
    'InstrumentCurationTest::testArchiveRestoreRbacAndDenominatorExclusion' => static function (): void {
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
        (new MigrationService($pdo))->backfill();

        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $dash = new DashboardService($pdo);

        $officers = $tracker->listActiveOfficers();
        $chairId = (int) $officers[0]['officer_id'];
        $secFac = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'FACULTY' LIMIT 1")->fetchColumn();
        $secLoad = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'LOAD' LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($secFac > 0 && $secLoad > 0, 'FACULTY and LOAD sections must exist');

        $created = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Archive Test Artifact',
            'lead_officer_id' => $chairId,
            'program_code' => 'BSCS',
            'section_id' => $secFac,
        ]);
        $did = (int) $created['deliverable_id'];

        // Non-steering PIC must receive 403 on archive/restore/edit-structure/section-update
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $chairId): void {
            $tracker->archiveDeliverable($did, $chairId, ['PIC'], [
                'row_version' => 1,
                'archive_reason' => 'Duplicate',
            ]);
        }, 'Steering Committee');

        $beforeDash = $dash->getDashboardData($chairId, ['CHAIRPERSON']);
        $beforeTot = (int) $beforeDash['overall_total'];

        // Archive as CHAIRPERSON
        $archived = $tracker->archiveDeliverable($did, $chairId, ['CHAIRPERSON'], [
            'row_version' => (int) $created['row_version'],
            'archive_reason' => 'Duplicate requirement',
        ]);
        TestAssert::assertTrue(!empty($archived['archived_at']), 'archived_at must be set');

        // Excluded from Dashboard denominator and active tracker list
        $afterDash = $dash->getDashboardData($chairId, ['CHAIRPERSON']);
        TestAssert::assertSame($beforeTot - 1, (int) $afterDash['overall_total'], 'Dashboard total must exclude archived deliverable');

        $activeRows = $tracker->listForTracker($chairId, ['CHAIRPERSON'], ['officer_id' => (string) $chairId])['flat'];
        $foundActive = array_filter($activeRows, static fn(array $r): bool => (int) $r['deliverable_id'] === $did);
        TestAssert::assertSame(0, count($foundActive), 'Archived deliverable must not appear in active tracker list');

        // Visible in evaluation-tool only when show_archived=true
        $wbHidden = $eval->getCriterionWorkbench('BSCS', $secFac, $chairId, ['CHAIRPERSON'], 'evaluation', false);
        $wbShown = $eval->getCriterionWorkbench('BSCS', $secFac, $chairId, ['CHAIRPERSON'], 'evaluation', true);
        $inHidden = array_filter($wbHidden['tasks'], static fn(array $r): bool => (int) $r['deliverable_id'] === $did);
        $inShown = array_filter($wbShown['tasks'], static fn(array $r): bool => (int) $r['deliverable_id'] === $did);
        TestAssert::assertSame(0, count($inHidden), 'Archived item hidden by default in criterion workbench');
        TestAssert::assertSame(1, count($inShown), 'Archived item visible when showArchived=true');

        // Restore as CHAIRPERSON
        $restored = $tracker->restoreDeliverable($did, $chairId, ['CHAIRPERSON'], [
            'row_version' => (int) $archived['row_version'],
        ]);
        TestAssert::assertTrue(empty($restored['archived_at']), 'archived_at must be cleared on restore');
        $restoredDash = $dash->getDashboardData($chairId, ['CHAIRPERSON']);
        TestAssert::assertSame($beforeTot, (int) $restoredDash['overall_total'], 'Restored deliverable must return to dashboard denominator');
    },

    'InstrumentCurationTest::testEditStructureRemapAndUpdateSection' => static function (): void {
        $pdo = Database::pdo('test');
        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $officers = $tracker->listActiveOfficers();
        $chairId = (int) $officers[0]['officer_id'];
        $secFac = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'FACULTY' LIMIT 1")->fetchColumn();
        $secLoad = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'LOAD' LIMIT 1")->fetchColumn();

        $created = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Original Artifact Title',
            'requirement_description' => 'Original exhibit and compliance criteria',
            'lead_officer_id' => $chairId,
            'program_code' => 'BSIS',
            'section_id' => $secFac,
        ]);
        TestAssert::assertContains('FACULTY', (string) ($created['eval_area'] ?? ''), 'eval_area must derive from selected section_id');
        TestAssert::assertSame('Original exhibit and compliance criteria', (string) ($created['requirement_description'] ?? ''), 'createDeliverable must persist requirement_description');

        $ctrl = new \App\Http\PortalController($pdo);
        $trkHtml = $ctrl->showTracker([
            'officer_id' => $chairId,
            'full_name' => 'Chair Tester',
            'roles' => ['CHAIRPERSON'],
            'csrf_token' => 'test-csrf',
        ], []);
        TestAssert::assertContains('id="add-section-id"', $trkHtml, 'Add Requirement modal must include Part->Area->Criterion select');
        TestAssert::assertContains('id="add-desc"', $trkHtml, 'Add Requirement modal must include separate Description field');
        TestAssert::assertContains('id="str-desc"', $trkHtml, 'Edit Requirement modal must include separate Description field');
        TestAssert::assertContains('<optgroup label="Part I: General Requirements">', $trkHtml, 'Add/Edit Requirement modals must group Part I sections');
        TestAssert::assertContains('<optgroup label="Part II: Program Requirements">', $trkHtml, 'Add/Edit Requirement modals must group Part II sections');
        $strSecsPos = strpos($trkHtml, 'id="str-secs"');
        TestAssert::assertTrue($strSecsPos !== false, 'Edit Requirement modal must include str-secs');
        TestAssert::assertContains('id="str-primary-sec"', $trkHtml, 'Edit Requirement modal must include primary Part->Area->Criterion dropdown');
        $strSecsSnippet = substr($trkHtml, (int) $strSecsPos, 500);
        TestAssert::assertContains('<optgroup label="Part I: General Requirements">', $strSecsSnippet, 'str-secs must group Part I sections');
        TestAssert::assertContains('data-edit-structure=', $trkHtml, 'Steering Committee must see Edit / Remap button in Per-Person Tracker');
        $picTrkHtml = $ctrl->showTracker([
            'officer_id' => $chairId,
            'full_name' => 'Regular PIC',
            'roles' => ['PIC'],
            'csrf_token' => 'test-csrf',
        ], []);
        TestAssert::assertFalse(str_contains($picTrkHtml, 'data-edit-structure='), 'Regular PIC must not see Edit / Remap button in Per-Person Tracker');
        $did = (int) $created['deliverable_id'];

        // Stale row_version must throw 409
        TestAssert::assertThrows(RuntimeException::class, static function () use ($tracker, $did, $chairId, $secLoad): void {
            $tracker->editDeliverableStructure($did, $chairId, ['CHAIRPERSON'], [
                'row_version' => 99999,
                'required_artifact' => 'Updated Artifact Title',
                'section_ids' => [$secLoad],
            ]);
        }, 'modified by another user');

        // Edit fields + remap from FACULTY to LOAD
        $edited = $tracker->editDeliverableStructure($did, $chairId, ['CHAIRPERSON'], [
            'row_version' => (int) $created['row_version'],
            'eval_area' => '06_LOAD — Updated Area Label',
            'program_scope' => 'BSIS',
            'task_type' => 'EXECUTION',
            'doc_code' => 'BSIS-TSK-999',
            'required_artifact' => 'Updated Artifact Title',
            'requirement_description' => 'Updated separate description for CHED exhibit',
            'finding_summary' => 'Updated RQAT Finding',
            'target_gate_date' => '2027-01-16',
            'lead_officer_id' => $chairId,
            'section_ids' => [$secLoad],
        ]);
        TestAssert::assertSame('Updated Artifact Title', $edited['required_artifact']);
        TestAssert::assertSame('Updated separate description for CHED exhibit', (string) ($edited['requirement_description'] ?? ''));
        TestAssert::assertSame('EXECUTION', $edited['task_type']);
        TestAssert::assertSame('2027-01-16', $edited['target_gate_date']);

        $wbAfter = $eval->getCriterionWorkbench('BSIS', $secLoad, $chairId, ['CHAIRPERSON'], 'evaluation', false);
        $matchedTasks = array_values(array_filter($wbAfter['tasks'], static fn (array $t): bool => (int) $t['deliverable_id'] === $did));
        TestAssert::assertSame(1, count($matchedTasks), 'Remapped deliverable must appear under LOAD workbench');
        TestAssert::assertSame([$secLoad], array_map('intval', $matchedTasks[0]['mapped_section_ids'] ?? []), 'Workbench task must include mapped_section_ids');

        $mappedSecs = $pdo->query('SELECT section_id FROM v4_deliverable_criteria_map WHERE deliverable_id = ' . $did)->fetchAll(PDO::FETCH_COLUMN);
        TestAssert::assertSame([$secLoad], array_map('intval', $mappedSecs), 'Criteria mapping must be replaced with secLoad');

        // Update criterion section title
        $origTitle = (string) $pdo->query('SELECT title FROM instrument_sections WHERE section_id = ' . $secLoad)->fetchColumn();
        $updatedSec = $eval->updateSection($secLoad, ['CHAIRPERSON'], [
            'part_type' => 'PART_II',
            'title' => $origTitle . ' (Edited)',
        ]);
        TestAssert::assertSame($origTitle . ' (Edited)', $updatedSec['title']);

        // Restore original section title
        $eval->updateSection($secLoad, ['CHAIRPERSON'], [
            'part_type' => 'PART_II',
            'title' => $origTitle,
        ]);
    },

    'InstrumentCurationTest::testDeduplicatesRepeatedAreaFindingsAndComments' => static function (): void {
        $pdo = Database::pdo('test');
        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $officers = $tracker->listActiveOfficers();
        $chairId = (int) $officers[0]['officer_id'];
        $secLoad = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'LOAD' LIMIT 1")->fetchColumn();

        $d1 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Dedup Test A',
            'lead_officer_id' => $chairId,
            'program_code' => 'BSCS',
            'section_id' => $secLoad,
        ]);
        $d2 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], [
            'task_type' => 'DOCUMENT',
            'title' => 'Dedup Test B',
            'lead_officer_id' => $chairId,
            'program_code' => 'BSCS',
            'section_id' => $secLoad,
        ]);

        $sharedFinding = 'Shared CHED RQAT Finding: Max 4 preps per faculty.';
        $tracker->addComment((int) $d1['deliverable_id'], $chairId, 'Blocker / Issue', $sharedFinding);
        $tracker->addComment((int) $d2['deliverable_id'], $chairId, 'Blocker / Issue', $sharedFinding);

        $wb = $eval->getCriterionWorkbench('BSCS', $secLoad, $chairId, ['CHAIRPERSON']);
        $matchingFindings = array_filter($wb['pinned_findings'], static fn(array $f): bool => str_contains((string) $f['body'], $sharedFinding));
        $matchingComments = array_filter($wb['comments'], static fn(array $c): bool => str_contains((string) $c['body'], $sharedFinding));
        TestAssert::assertSame(1, count($matchingFindings), 'Identical pinned finding must appear only once per criterion');
        TestAssert::assertSame(0, count($matchingComments), 'Findings must not duplicate into Area comments stream');
    },

    'InstrumentCurationTest::testWeightedPointSystemProgress' => static function (): void {
        $pdo = Database::pdo('test');
        $tracker = new TrackerService($pdo);
        $eval = new EvaluationService($pdo);
        $officers = $tracker->listActiveOfficers();
        $chairId = (int) $officers[0]['officer_id'];

        // Use IPR_POLICY for BSIS (clean slate) and add 4 items across all 4 statuses
        $secIpr = (int) $pdo->query("SELECT section_id FROM instrument_sections WHERE section_code = 'IPR_POLICY' LIMIT 1")->fetchColumn();
        $pdo->exec("DELETE FROM v4_deliverable_criteria_map WHERE program_code = 'BSIS' AND section_id = " . $secIpr);

        $d1 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], ['task_type' => 'EXECUTION', 'title' => 'Pt Not Started', 'lead_officer_id' => $chairId, 'program_code' => 'BSIS', 'section_id' => $secIpr]);
        $d2 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], ['task_type' => 'EXECUTION', 'title' => 'Pt Drafting', 'lead_officer_id' => $chairId, 'program_code' => 'BSIS', 'section_id' => $secIpr]);
        $d3 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], ['task_type' => 'EXECUTION', 'title' => 'Pt For Review', 'lead_officer_id' => $chairId, 'program_code' => 'BSIS', 'section_id' => $secIpr]);
        $d4 = $tracker->createDeliverable($chairId, ['CHAIRPERSON'], ['task_type' => 'EXECUTION', 'title' => 'Pt Finalized', 'lead_officer_id' => $chairId, 'program_code' => 'BSIS', 'section_id' => $secIpr]);

        $tracker->updateDeliverable((int) $d2['deliverable_id'], $chairId, ['CHAIRPERSON'], ['row_version' => 1, 'v4_status' => 'Drafting']);
        $tracker->updateDeliverable((int) $d3['deliverable_id'], $chairId, ['CHAIRPERSON'], ['row_version' => 1, 'v4_status' => 'For Review']);
        $tracker->updateDeliverable((int) $d4['deliverable_id'], $chairId, ['CHAIRPERSON'], ['row_version' => 1, 'v4_status' => 'Finalized']);

        // (0.00 + 0.25 + 0.50 + 1.00) / 4 * 100 = 43.8%
        $wb = $eval->getCriterionWorkbench('BSIS', $secIpr, $chairId, ['CHAIRPERSON']);
        TestAssert::assertSame(43.8, (float) $wb['task_pct'], 'Weighted task_pct must equal 43.8%');
    },
];
