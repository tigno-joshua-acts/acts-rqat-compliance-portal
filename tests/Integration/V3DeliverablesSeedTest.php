<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\DeliverablesV3Seeder;
use App\Domain\Seeder;

return [
    'V3DeliverablesSeedTest::testSeedsAll140DeliverablesAnd1523MirrorFilesIdempotently' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::reset();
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

        $fixture = dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz';
        $res1 = DeliverablesV3Seeder::seedFromJson($pdo, $fixture);
        $res2 = DeliverablesV3Seeder::seedFromJson($pdo, $fixture);

        TestAssert::assertSame(140, $res1['deliverables'], 'Must seed 140 LTR deliverables');
        TestAssert::assertSame(1523, $res1['mirror_files'], 'Must seed 1523 mirror files');
        TestAssert::assertSame(3, $res1['trackers'], 'Must seed 3 RQAT Tracker baselines');
        TestAssert::assertSame(140, $res2['deliverables'], 'Idempotent re-seed must stay 140');

        $dbDeliv = (int) $pdo->query('SELECT COUNT(*) FROM v3_deliverables')->fetchColumn();
        $dbMirror = (int) $pdo->query('SELECT COUNT(*) FROM v3_mirror_files')->fetchColumn();
        $dbQuarantined = (int) $pdo->query("SELECT COUNT(*) FROM v3_mirror_files WHERE hygiene_status = 'QUARANTINED'")->fetchColumn();
        $dbLegacyDoc = (int) $pdo->query("SELECT COUNT(*) FROM v3_mirror_files WHERE hygiene_status = 'LEGACY_DOC_WARNING'")->fetchColumn();
        $dbTrackers = (int) $pdo->query('SELECT COUNT(*) FROM v3_rqat_tracker_baselines')->fetchColumn();

        TestAssert::assertSame(140, $dbDeliv, 'DB v3_deliverables count must be 140');
        TestAssert::assertSame(1523, $dbMirror, 'DB v3_mirror_files count must be 1523');
        TestAssert::assertSame(12, $dbQuarantined, 'DB quarantined count must be 12 (no LTR false positives)');
        TestAssert::assertSame(74, $dbLegacyDoc, 'DB legacy .doc count must be 74');
        TestAssert::assertSame(3, $dbTrackers, 'DB tracker baselines must be 3');
    },
];
