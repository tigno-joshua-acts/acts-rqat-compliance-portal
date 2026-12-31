<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ApplicationIntakeService;
use App\Domain\ComplianceRollupService;
use App\Domain\DeliverablesV3Seeder;
use App\Domain\GDriveSyncService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\InstrumentEngineService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;
use App\Http\GovernanceController;

return [
    'V3CommandCenterHttpTest::testRendersSprintCommandCenterAndPlainEnglishPermits' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::reset();
        Env::load('test');
        $pdo = Database::pdo('test');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );
        DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');

        $gov = new InstitutionGovernanceService($pdo);
        $intake = new ApplicationIntakeService($pdo);
        $roster = new RosterRepository($pdo);
        $instEngine = new InstrumentEngineService($pdo);
        $rollup = new ComplianceRollupService($pdo, $instEngine);
        $gdrive = new GDriveSyncService($pdo);
        $ctrl = new GovernanceController($gov, $intake, $roster, $rollup, $pdo, $gdrive);

        $session = [
            'officer_id' => 1,
            'full_name' => 'TIGNO, JOSHUA',
            'institutional_title' => 'IICT Secretariat & BSEMC Chair',
            'csrf_token' => 'tok_v3',
            'step_up_age_seconds' => 10,
        ];

        $overviewHtml = $ctrl->showOverview($session);
        TestAssert::assertContains('Sprint Command Center', $overviewHtml);
        TestAssert::assertContains('Jan 9 Internal Gate', $overviewHtml);
        TestAssert::assertContains('Jan 27 CHED Hard Stop', $overviewHtml);
        TestAssert::assertContains('Google Drive Two-Way Sync', $overviewHtml);
        TestAssert::assertContains('ACTS-2026-LTR-001', $overviewHtml);
        TestAssert::assertContains('140', $overviewHtml);

        $permitsHtml = $ctrl->showInstitution($session);
        TestAssert::assertContains('Blocker — Action Required', $permitsHtml);
        TestAssert::assertFalse(str_contains($permitsHtml, 'STATUTORY_BLOCKER'), 'No raw STATUTORY_BLOCKER enum in Permits UI');
    },
];
