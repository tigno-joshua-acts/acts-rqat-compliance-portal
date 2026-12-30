<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ComplianceRollupService;
use App\Domain\ExistingFindingsSeeder;
use App\Domain\InstrumentEngineService;
use App\Domain\Seeder;

return [
    'ComplianceRollupTest::testPerAreaAndPortfolioCompliancePercentages' => static function (): void {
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
        ExistingFindingsSeeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/existing_rqat_seed.json');

        $rollupSvc = new ComplianceRollupService($pdo, new InstrumentEngineService($pdo));
        $portfolio = $rollupSvc->listPortfolioRollups();

        TestAssert::assertSame(3, count($portfolio), 'Portfolio must list BSCS, BSEMC, and BSIS');

        $bscs = null;
        $bsemc = null;
        foreach ($portfolio as $row) {
            if ($row['program_code'] === 'BSCS') {
                $bscs = $row;
            }
            if ($row['program_code'] === 'BSEMC') {
                $bsemc = $row;
            }
        }
        TestAssert::assertTrue($bscs !== null && $bsemc !== null);

        // BSCS has 3 complied Part I sections seeded (APPLICATION, ESTABLISHMENT, SITE_OWNERSHIP)
        TestAssert::assertSame(3, $bscs['areas']['part_1_general']['complied']);
        TestAssert::assertTrue($bscs['areas']['part_1_general']['pct'] > 0.0);
        // BSEMC inherits BSCS Part I sections via Lead-Sibling link
        TestAssert::assertSame(3, $bsemc['areas']['part_1_general']['complied']);
        TestAssert::assertTrue($bsemc['areas']['part_1_general']['inherited_from_lead']);
        // CAPA findings exist for BSCS (0 complied initially -> 0%)
        TestAssert::assertSame(0.0, $bscs['areas']['capa_remediation']['pct']);
        TestAssert::assertTrue($bscs['areas']['capa_remediation']['total'] >= 2);
        // Overall item-weighted % must be > 0 and < 100
        TestAssert::assertTrue($bscs['overall_pct'] > 0.0 && $bscs['overall_pct'] < 100.0);
    },
];
