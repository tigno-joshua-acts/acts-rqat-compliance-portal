<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\TrackerService;
use App\Http\PortalController;

return [
    'RegressionSuiteTest::testGetApiEndpointsEnvelopeAndRbac' => static function (): void {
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
        (new \App\Domain\MigrationService($pdo))->backfill();

        $ctrl = new PortalController($pdo);
        $adminId = (int) $pdo->query("SELECT officer_id FROM officer_roles WHERE role_code IN ('MIS_ADMIN','SUPER_ADMIN') LIMIT 1")->fetchColumn();
        $picId = (int) $pdo->query("SELECT officer_id FROM officers WHERE officer_id <> {$adminId} AND is_active = 1 LIMIT 1")->fetchColumn();
        TestAssert::assertTrue($adminId > 0 && $picId > 0, 'Seeded admin and second officer must exist');

        $adminSess = ['officer_id' => $adminId, 'roles' => ['SUPER_ADMIN'], 'csrf_token' => 't'];
        $picSess = ['officer_id' => $picId, 'roles' => ['PIC'], 'csrf_token' => 't'];

        foreach (['/api/cycles', '/api/dashboard', '/api/tracker?limit=5', '/api/evaluation?program_code=BSCS', '/api/roster?limit=5'] as $ep) {
            [$p, $qs] = array_pad(explode('?', $ep, 2), 2, '');
            parse_str($qs, $q);
            $res = $ctrl->handleGetApi($p, $adminSess, $q);
            TestAssert::assertSame(200, $res['status'], $ep . ' must return 200');
            TestAssert::assertTrue((bool) ($res['json']['ok'] ?? false), $ep . ' ok must be true');
        }

        $rosterForbidden = $ctrl->handleGetApi('/api/roster', $picSess, []);
        TestAssert::assertSame(403, $rosterForbidden['status']);
        TestAssert::assertSame('HTTP_403', $rosterForbidden['json']['error']['code'] ?? '');

        $notFound = $ctrl->handleGetApi('/api/unknown-endpoint', $adminSess, []);
        TestAssert::assertSame(404, $notFound['status']);
        TestAssert::assertSame('NOT_FOUND', $notFound['json']['error']['code'] ?? '');

        $did = (int) (new TrackerService($pdo))->listForTracker($adminId, ['SUPER_ADMIN'], [])['flat'][0]['deliverable_id'];
        $delivRes = $ctrl->handleGetApi('/api/deliverables/' . $did, $adminSess, []);
        TestAssert::assertSame(200, $delivRes['status']);
        TestAssert::assertSame($did, (int) ($delivRes['json']['deliverable']['deliverable_id'] ?? 0));

        $commentsRes = $ctrl->handleGetApi('/api/comments', $adminSess, ['deliverable_id' => (string) $did]);
        TestAssert::assertSame(200, $commentsRes['status']);
        TestAssert::assertTrue(is_array($commentsRes['json']['comments'] ?? null));
    },
    'RegressionSuiteTest::testPrintViewsCspComplianceAndCycleModalCss' => static function (): void {
        $pdo = Database::pdo('test');
        $ctrl = new PortalController($pdo);
        $adminId = (int) $pdo->query("SELECT officer_id FROM officer_roles WHERE role_code IN ('MIS_ADMIN','SUPER_ADMIN') LIMIT 1")->fetchColumn();
        $sess = ['officer_id' => $adminId, 'full_name' => 'Admin Tester', 'roles' => ['SUPER_ADMIN'], 'csrf_token' => 't'];

        foreach ([
            $ctrl->renderBinderToolkit($sess, ['program' => 'BSCS', 'part' => 'PART_I']),
            $ctrl->renderPrintInstrument($sess, 'BSCS', []),
            $ctrl->renderPrintTracker($sess, []),
        ] as $html) {
            TestAssert::assertFalse(str_contains($html, '<style'), 'Print HTML must not contain inline <style> tags');
            TestAssert::assertFalse((bool) preg_match('/\sstyle="/i', $html), 'Print HTML must not contain inline style="" attributes');
        }

        $css = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.css');
        TestAssert::assertContains('.modal-backdrop', $css, 'Cycle modal backdrop CSS must be defined');
        TestAssert::assertContains('.modal-card-wide', $css, 'Cycle modal wide card CSS must be defined');
        TestAssert::assertContains('.insights-author-select', $css);
        $js = (string) file_get_contents(dirname(__DIR__, 2) . '/public/assets/app.js');
        TestAssert::assertContains('const apiErr =', $js, 'app.js must normalize structured API error envelopes');

        $dashHtml = $ctrl->showDashboard($sess, []);
        TestAssert::assertContains('id="cycle-switcher-popover"', $dashHtml, 'Dashboard topbar must include Quick Cycle Switcher popover');
        TestAssert::assertContains('Part I Host', $dashHtml, 'Quick Cycle Switcher must surface Part I Host ownership');
        TestAssert::assertContains('href="/cycles"', $dashHtml, 'Quick Cycle Switcher must link to /cycles workspace');

        $cyclesHtml = $ctrl->showCycles($sess, []);
        TestAssert::assertContains('Compliance Cycles (GP / Renewal / GR)', $cyclesHtml);
        TestAssert::assertContains('id="cycles-page-alert"', $cyclesHtml, 'Cycles workspace must include inline alert banner');
        TestAssert::assertContains('name="inherit_part1" value="0"', $cyclesHtml, 'Cycle form must include hidden false fallback for unchecked inherit_part1');
        TestAssert::assertContains('/api/cycles/transfer-part1', $cyclesHtml, 'Cycles workspace must include Part I host transfer UI');
        TestAssert::assertContains('id="form-cycles-page-create"', $cyclesHtml);
        TestAssert::assertContains('id="form-cycles-page-transfer"', $cyclesHtml);
        TestAssert::assertContains('id="modal-edit-cycle"', $cyclesHtml);
        TestAssert::assertContains('id="cyp-preview"', $cyclesHtml, 'Cycles workspace must include live carry-forward preview');
        TestAssert::assertContains('value="BSCS" selected', $cyclesHtml, 'Cycle creation must default primary program to BSCS');

        $cycSvc = new \App\Domain\CycleService($pdo);
        $progs = $cycSvc->listActivePrograms();
        TestAssert::assertTrue(count($progs) >= 3, 'listActivePrograms must return cataloged programs');
        $defCycleId = (int) $cycSvc->getDefaultCycle()['cycle_id'];
        $preview = $cycSvc->previewCarryForward($defCycleId, ['BSCS'], false);
        TestAssert::assertTrue($preview['total_to_clone'] >= 1, 'Carry-forward preview must count BSCS deliverables');

        $picId = (int) $pdo->query("SELECT officer_id FROM officers WHERE officer_id <> {$adminId} AND is_active = 1 LIMIT 1")->fetchColumn();
        $picPrev = $ctrl->handleGetApi('/api/cycles/preview', ['officer_id' => $picId, 'roles' => ['PIC']], ['source_cycle_id' => (string) $defCycleId]);
        TestAssert::assertSame(403, $picPrev['status']);
        $admPrev = $ctrl->handleGetApi('/api/cycles/preview', $sess, ['source_cycle_id' => (string) $defCycleId, 'program_scope_csv' => 'BSCS', 'inherit_part1' => '1']);
        TestAssert::assertSame(200, $admPrev['status']);
        TestAssert::assertTrue((int) ($admPrev['json']['preview']['total_to_clone'] ?? 0) >= 1);
    },
];
