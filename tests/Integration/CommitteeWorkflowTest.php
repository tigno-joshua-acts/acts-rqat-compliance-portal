<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\CommitteeWorkflowService;
use App\Domain\Seeder;

return [
    'CommitteeWorkflowTest::testFiveGateDualHatAntiSelfReviewAndGate4Clearance' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );

        $instId = (int) $pdo->query('SELECT institution_id FROM institution_profile LIMIT 1')->fetchColumn();
        $instituteId = (int) $pdo->query('SELECT institute_id FROM institutes LIMIT 1')->fetchColumn();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
        $appId = (int) $pdo->lastInsertId();

        // Lookup seeded officers
        $findOfficer = static function (string $needle) use ($pdo): int {
            $s = $pdo->prepare('SELECT officer_id FROM officers WHERE full_name LIKE ? LIMIT 1');
            $s->execute(['%' . $needle . '%']);
            return (int) $s->fetchColumn();
        };

        $tignoId = $findOfficer('Tigno');
        $buenaventuraId = $findOfficer('Buenaventura');
        $yamsonId = $findOfficer('Yamson');
        $valeraId = $findOfficer('Valera');
        $vpaaId = $findOfficer('Abalos') ?: $tignoId;
        $vpsasId = $findOfficer('Villanueva') ?: $valeraId;

        $svc = new CommitteeWorkflowService($pdo);

        // Rule 2 & 3: IICT item authored by Tigno (with Joint PIC Yamson)
        // Gate 2 MUST swap to IMPS Secretariat (Buenaventura); Tigno advancing Gate 2 throws GATE_ROUTING_CONFLICT
        $itemId = $svc->createItem(
            $appId,
            'BSCS Curriculum Prospectus',
            'IICT',
            $tignoId,
            [$yamsonId],
            'https://drive.google.com/file/d/bscs-curr-draft'
        );
        $svc->advanceGate($itemId, $tignoId, 'Consolidated Gate 1 draft');

        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $svc->advanceGate($itemId, $tignoId, 'Self-review attempt'),
            'GATE_ROUTING_CONFLICT'
        );

        // Buenaventura (IMPS Secretariat) clears Gate 2
        $svc->advanceGate($itemId, $buenaventuraId, 'Secretariat QC passed');

        // Gate 3: Yamson (IICT Co-Chair) cannot review own unit/joint item -> GATE_ROUTING_CONFLICT; Valera (IMPS) can
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $svc->advanceGate($itemId, $yamsonId, 'Self-unit Gate 3 attempt'),
            'GATE_ROUTING_CONFLICT'
        );
        $svc->advanceGate($itemId, $valeraId, 'Substantive CMO review passed');

        // Loop-back test: Changes Requested at Gate 4 returns to Gate 1
        $svc->requestChanges($itemId, $vpaaId, 'Clarify Elective 3 prerequisites');
        $itemAfterLoop = $svc->getItem($itemId);
        TestAssert::assertSame(1, (int) $itemAfterLoop['current_gate']);
        TestAssert::assertSame('CHANGES_REQUESTED', (string) $itemAfterLoop['gate_status']);

        // Gate 4 Readiness & Lock: with open blockers in Epic 2/3/4, Gate 4 is locked!
        $readiness = $svc->evaluateGate4Readiness($appId);
        TestAssert::assertTrue($readiness['gate4_locked']);
        TestAssert::assertTrue(count($readiness['blocking_reasons']) > 0);

        // VPAA-supervised item requires VP_SAS counter-signer at Gate 4
        $vpaaItemId = $svc->createItem($appId, 'VPAA IQAA Manual', 'VPAA', $vpaaId, [], 'https://drive.google.com/file/d/iqaa');
        $routing = $svc->resolveGateReviewers('VPAA', $vpaaId, []);
        TestAssert::assertTrue($routing['requires_vp_sas_countersign']);

        // Force-bypass Gate 4 while locked must fail; explicit committee hold + clearance when unlocked works
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $svc->issueGate4Clearance($appId, $vpaaId, $vpsasId),
            'GATE4_LOCKED'
        );

        // Record committee meeting & hold
        $meetingId = $svc->recordMeeting($appId, '2026-12-30', 'GP Pre-Filing Gate Review', [$vpaaId, $vpsasId, $tignoId], true, 'Pending SB-01 SEC verification', $vpaaId);
        TestAssert::assertTrue($meetingId > 0);
    },
];
