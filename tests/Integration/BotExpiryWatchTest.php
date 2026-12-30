<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\GovernanceExpiryService;

return [
    'BotExpiryWatchTest::testOmnibusBotBatchingNotarizationAndExpiryAlerts' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');

        $pdo->exec("INSERT INTO institution_profile (institution_code, institution_name, short_name, sec_reg_no) VALUES ('ACTS', 'ACTS College', 'ACTS', 'SEC-001')");
        $instId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO institutes (code, name) VALUES ('IICT', 'Institute of Information and Computing Technology')");
        $instituteId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
        $appId = (int) $pdo->lastInsertId();

        $svc = new GovernanceExpiryService($pdo);
        $svc->addBotItem($appId, 'CURRICULUM', 'BSCS AY 2026-2027 Prospectus');
        $svc->addBotItem($appId, 'IPR', 'ACTS IPR Policy & Manual');
        $svc->addBotItem($appId, 'CAPEX', 'GPU Lab Workstation Capex');

        $pending = $svc->listBotItems($appId, 'PENDING');
        TestAssert::assertSame(3, count($pending));

        $ratifiedCount = $svc->ratifyOmnibus($appId, 'BOT-OMNIBUS-2026-12');
        TestAssert::assertSame(3, $ratifiedCount);
        $ratified = $svc->listBotItems($appId, 'RATIFIED');
        TestAssert::assertSame(3, count($ratified));
        TestAssert::assertSame('BOT-OMNIBUS-2026-12', $ratified[0]['omnibus_resolution_no']);

        // Expiry alerts relative to 2026-12-30
        $svc->addExpiryItem($appId, 'FSIC', 'FSIC-001', true, '2026-12-20', 'Lapsed FSIC');
        $svc->addExpiryItem($appId, 'DENTAL_MOA', 'DEN-001', true, '2027-01-15', '16 days left');
        $svc->addExpiryItem($appId, 'HOSPITAL_MOA', 'HSP-001', false, '2027-02-15', '47 days left, unnotarized');
        $svc->addExpiryItem($appId, 'PRC_ID', 'PRC-001', false, '2027-03-15', '75 days left');
        $svc->addExpiryItem($appId, 'SECURITY_MOA', 'SEC-MOA-1', true, '2027-08-01', '>90 days');

        $alerts = $svc->evaluateExpiryAlerts($appId, '2026-12-30');
        $tiers = [];
        foreach ($alerts as $a) {
            $tiers[$a['reference_no']] = $a['alert_tier'];
        }
        TestAssert::assertSame('EXPIRED', $tiers['FSIC-001']);
        TestAssert::assertSame('CRITICAL_30D', $tiers['DEN-001']);
        TestAssert::assertSame('WARNING_60D', $tiers['HSP-001']);
        TestAssert::assertSame('NOTICE_90D', $tiers['PRC-001']);
        TestAssert::assertSame('OK', $tiers['SEC-MOA-1']);
    },
];
