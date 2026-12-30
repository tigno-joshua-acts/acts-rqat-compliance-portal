<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ExistingFindingsSeeder;
use App\Domain\Seeder;

return [
    'ExistingFindingsSeederTest::testSeedsProgramsEvaluationsFindingsAndIsIdempotent' => static function (): void {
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
        $fixture = dirname(__DIR__, 2) . '/scripts/fixtures/existing_rqat_seed.json';
        ExistingFindingsSeeder::seedFromJson($pdo, $fixture);

        $appsCount = (int) $pdo->query('SELECT COUNT(*) FROM applications')->fetchColumn();
        $evalCount = (int) $pdo->query('SELECT COUNT(*) FROM rqat_evaluations')->fetchColumn();
        $findingCount = (int) $pdo->query('SELECT COUNT(*) FROM capa_findings')->fetchColumn();

        TestAssert::assertSame(3, $appsCount, 'BSCS, BSEMC, and BSIS must be seeded');
        TestAssert::assertSame(3, $evalCount, 'Three December 10, 2026 RQAT evaluations must be seeded');
        TestAssert::assertTrue($findingCount >= 6, 'Existing CAPA findings must be seeded');

        // Verify Lead-Sibling Part I inheritance link
        $bscsId = (int) $pdo->query("SELECT application_id FROM applications WHERE program_code = 'BSCS'")->fetchColumn();
        $bsemcLead = (int) $pdo->query("SELECT lead_application_id FROM applications WHERE program_code = 'BSEMC'")->fetchColumn();
        $bsisLead = (int) $pdo->query("SELECT lead_application_id FROM applications WHERE program_code = 'BSIS'")->fetchColumn();
        TestAssert::assertSame($bscsId, $bsemcLead);
        TestAssert::assertSame($bscsId, $bsisLead);

        // Simulate user progress on one finding and re-run seeder -> must not duplicate or overwrite
        $pdo->exec("UPDATE capa_findings SET draft_status = 'DONE' WHERE finding_code = 'F-01' LIMIT 1");
        $res2 = ExistingFindingsSeeder::seedFromJson($pdo, $fixture);

        TestAssert::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM applications')->fetchColumn());
        TestAssert::assertSame(3, (int) $pdo->query('SELECT COUNT(*) FROM rqat_evaluations')->fetchColumn());
        TestAssert::assertSame($findingCount, (int) $pdo->query('SELECT COUNT(*) FROM capa_findings')->fetchColumn());
        TestAssert::assertSame('DONE', (string) $pdo->query("SELECT draft_status FROM capa_findings WHERE finding_code = 'F-01' LIMIT 1")->fetchColumn());
        TestAssert::assertTrue($res2['applications'] === 3);
    },
];
