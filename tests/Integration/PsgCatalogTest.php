<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\PsgCatalogService;

return [
    'PsgCatalogTest::testMigrationAndExtensiblePsgCatalog' => static function (): void {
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
        $repeat = Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        TestAssert::assertSame([], $repeat, 'Repeat migration must apply 0 files');

        $svc = new PsgCatalogService($pdo);
        $seeded = $svc->seedFromJson('c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json');
        TestAssert::assertSame(7, $seeded);

        $all = $svc->listAll();
        TestAssert::assertSame(7, count($all));
        $bscs = $svc->findByCode('BSCS');
        TestAssert::assertTrue($bscs !== null, 'BSCS must exist');
        TestAssert::assertSame('CMO No. 25, s. 2015', $bscs['cmo_basis']);
        TestAssert::assertSame('IICT', $bscs['institute_code']);

        // Add custom CHED PSG without code changes
        $svc->upsertCustom([
            'program_code' => 'BSIT',
            'title' => 'Bachelor of Science in Information Technology',
            'cmo_basis' => 'CMO No. 25, s. 2015',
            'institute_code' => 'IICT',
            'total_units' => 150,
            'metadata' => ['culminating_output' => 'IT Capstone Project 1 & 2'],
        ]);
        $bsit = $svc->findByCode('BSIT');
        TestAssert::assertTrue($bsit !== null, 'Custom BSIT PSG must persist');
        TestAssert::assertSame(150, (int) $bsit['total_units']);
        TestAssert::assertSame(8, count($svc->listAll()));

        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $svc->upsertCustom([
                'program_code' => '',
                'title' => 'Invalid',
                'cmo_basis' => 'CMO 1',
                'institute_code' => 'IICT',
                'total_units' => 120,
            ]),
            'Program code is required'
        );
    },
];
