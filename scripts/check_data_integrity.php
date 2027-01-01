<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;
use App\Domain\EvaluationService;
use App\Domain\TrackerService;

Env::load(getenv('APP_ENV') ?: null);
$pdo = Database::pdo(getenv('APP_ENV') ?: null);

$errors = [];
$warnings = [];

// 1. Instrument Sections (Part -> Area)
$secCount = (int) $pdo->query('SELECT COUNT(*) FROM instrument_sections')->fetchColumn();
$partCounts = $pdo->query('SELECT part_type, COUNT(*) AS c FROM instrument_sections GROUP BY part_type')->fetchAll(PDO::FETCH_KEY_PAIR);
if ($secCount !== 29 || (int) ($partCounts['PART_I'] ?? 0) !== 17 || (int) ($partCounts['PART_II'] ?? 0) !== 12) {
    $errors[] = "Expected 29 instrument_sections (17 PART_I, 12 PART_II), got $secCount.";
}

// 2. Active Cycle & Section States (29 per program in default cycle)
$cycleSvc = new \App\Domain\CycleService($pdo);
$defaultCycle = $cycleSvc->getDefaultCycle();
$cycleId = (int) $defaultCycle['cycle_id'];
foreach ((new EvaluationService($pdo))->listProgramsForCycle($defaultCycle) as $prog) {
    $cntStmt = $pdo->prepare(
        'SELECT COUNT(*) FROM v5_cycle_section_states WHERE cycle_id = ? AND program_code = ?'
    );
    $cntStmt->execute([$cycleId, $prog]);
    $cnt = (int) $cntStmt->fetchColumn();
    if ($cnt !== 29) {
        $errors[] = "Program $prog has $cnt/29 v5_cycle_section_states in default cycle.";
    }
}

// 3. Deliverables & Mappings (active, non-archived in default cycle)
$delivStmt = $pdo->prepare('SELECT COUNT(*) FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL');
$delivStmt->execute([$cycleId]);
$totalDelivs = (int) $delivStmt->fetchColumn();
if ($totalDelivs < 80) {
    $errors[] = "Expected >= 80 active deliverables in default cycle, got $totalDelivs.";
}
$unmappedDelivs = (int) $pdo->query(
    'SELECT COUNT(*) FROM v3_deliverables d LEFT JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id WHERE m.deliverable_id IS NULL'
)->fetchColumn();
if ($unmappedDelivs > 0) {
    $errors[] = "$unmappedDelivs deliverables have no v4_deliverable_criteria_map entry.";
}
$orphanPics = (int) $pdo->query(
    'SELECT COUNT(*) FROM v3_deliverables d LEFT JOIN officers o ON o.officer_id = d.lead_officer_id WHERE o.officer_id IS NULL OR o.is_active = 0'
)->fetchColumn();
if ($orphanPics > 0) {
    $errors[] = "$orphanPics deliverables point to missing or inactive lead_officer_id.";
}
$missingLinks = (int) $pdo->query(
    "SELECT COUNT(*) FROM v3_deliverables WHERE task_type = 'DOCUMENT' AND (for_review_url = '' OR finalized_url = '')"
)->fetchColumn();
if ($missingLinks > 0) {
    $warnings[] = "$missingLinks DOCUMENT deliverables are missing for_review_url or finalized_url.";
}

// 4. Unmapped Areas in Tracker
$tracker = new TrackerService($pdo);
$allData = $tracker->listForTracker(1, ['CHAIRPERSON'], ['officer_id' => 'ALL']);
if ((int) $allData['total'] !== $totalDelivs) {
    $errors[] = "Tracker ALL count ({$allData['total']}) != v3_deliverables ($totalDelivs).";
}
foreach ($allData['parts'] as $pKey => $part) {
    if (isset($part['areas']['UNMAPPED'])) {
        $errors[] = "Tracker $pKey contains UNMAPPED area.";
    }
}

// 5. Sections with 0 mapped deliverables (informational warning)
$emptySecs = $pdo->query(
    'SELECT s.section_code FROM instrument_sections s LEFT JOIN v4_deliverable_criteria_map m ON m.section_id = s.section_id WHERE m.section_id IS NULL ORDER BY s.part_type, s.section_order'
)->fetchAll(PDO::FETCH_COLUMN);
if ($emptySecs !== []) {
    $warnings[] = 'Sections with 0 linked deliverables: ' . implode(', ', $emptySecs);
}

$report = [
    'ok' => $errors === [],
    'sections' => $secCount,
    'deliverables' => $totalDelivs,
    'mapped_links' => (int) $pdo->query('SELECT COUNT(*) FROM v4_deliverable_criteria_map')->fetchColumn(),
    'comments_and_insights' => (int) $pdo->query('SELECT COUNT(*) FROM v4_deliverable_comments')->fetchColumn(),
    'errors' => $errors,
    'warnings' => $warnings,
];
echo json_encode($report, JSON_PRETTY_PRINT) . "\n";
exit($errors === [] ? 0 : 1);
