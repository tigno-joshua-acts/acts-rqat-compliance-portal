<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\DeliverablesV3Seeder;
use App\Domain\DeliverableWorkbenchService;
use App\Domain\GDriveSyncService;
use App\Domain\Seeder;
use App\Http\WorkbenchController;

return [
    'V3WorkbenchHttpTest::testDeliverableStageUpdateAndDualHatAntiSelfReview' => static function (): void {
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

        $svc = new DeliverableWorkbenchService($pdo);
        $ctrl = new WorkbenchController($svc, new GDriveSyncService($pdo));

        $tignoId = (int) $pdo->query("SELECT officer_id FROM officers WHERE full_name = 'TIGNO, JOSHUA'")->fetchColumn();
        $valeraId = (int) $pdo->query("SELECT officer_id FROM officers WHERE full_name = 'VALERA, IGNA ANA'")->fetchColumn();
        $ltr4Row = $pdo->query("SELECT deliverable_id FROM v3_deliverables WHERE ltr_code = 'ACTS-2026-LTR-004' LIMIT 1")->fetch();
        $delivId = (int) $ltr4Row['deliverable_id'];

        $leadSession = ['officer_id' => $tignoId, 'full_name' => 'TIGNO, JOSHUA', 'csrf_token' => 'c1'];
        $reviewerSession = ['officer_id' => $valeraId, 'full_name' => 'VALERA, IGNA ANA', 'csrf_token' => 'c2'];

        // GDRIVE without Finalized URL must return 422
        $failRes = $ctrl->handleUpdate($leadSession, [
            '_csrf' => 'c1',
            'deliverable_id' => $delivId,
            'stage' => 'GDRIVE',
            'finalized_url' => '',
        ]);
        TestAssert::assertSame(422, $failRes['status'], 'GDRIVE stage requires Finalized PDF link');

        // Valid GDRIVE update
        $okRes = $ctrl->handleUpdate($leadSession, [
            '_csrf' => 'c1',
            'deliverable_id' => $delivId,
            'stage' => 'GDRIVE',
            'for_review_url' => 'https://drive.google.com/for-review',
            'finalized_url' => 'https://drive.google.com/finalized-pdf',
            'wet_signed_physical' => '1',
        ]);
        TestAssert::assertSame(200, $okRes['status']);

        // Lead PIC self-approval must be blocked (403)
        $selfSign = $ctrl->handleSignOff($leadSession, ['_csrf' => 'c1', 'deliverable_id' => $delivId, 'decision' => 'APPROVE']);
        TestAssert::assertSame(403, $selfSign['status'], 'Lead PIC cannot self-approve');

        // Independent Co-Chair (Dr. Valera) can approve
        $indSign = $ctrl->handleSignOff($reviewerSession, ['_csrf' => 'c2', 'deliverable_id' => $delivId, 'decision' => 'APPROVE']);
        TestAssert::assertSame(200, $indSign['status']);

        // Quarantine tab renders real defects
        $qHtml = $ctrl->showWorkbench($leadSession, ['tab' => 'quarantine']);
        TestAssert::assertContains('AYS SPCBA TOS P4.pdf', $qHtml);
    },
];
