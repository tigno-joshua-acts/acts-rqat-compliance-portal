<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ApplicationIntakeService;
use App\Domain\InstrumentEngineService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;

return [
    'InstrumentPartInheritanceTest::testGenerateRowsPicMappingAndLeadSiblingInheritance' => static function (): void {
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

        $roster = new RosterRepository($pdo);
        $institutes = $roster->listInstitutes();
        $iictId = 0;
        foreach ($institutes as $inst) {
            if ($inst['code'] === 'IICT') {
                $iictId = (int) $inst['institute_id'];
            }
        }
        $officers = $roster->listOfficersWithRoles();
        $actorId = (int) $officers[0]['officer_id'];

        $institutionId = (int) $pdo->query('SELECT institution_id FROM institution_profile LIMIT 1')->fetchColumn();
        $intake = new ApplicationIntakeService($pdo);
        $leadApp = $intake->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSCS',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
        ], $actorId);
        $leadId = (int) $leadApp['application_id'];

        $siblingApp = $intake->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSIS',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
            'lead_application_id' => $leadId,
        ], $actorId);
        $siblingId = (int) $siblingApp['application_id'];

        $engine = new InstrumentEngineService($pdo);
        $engine->seedCanonicalSections('c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\ched_instrument_schema.json');

        $engine->ensureApplicationInstrument($leadId);
        $engine->ensureApplicationInstrument($siblingId);

        $leadRows = $engine->listInstrumentRows($leadId);
        TestAssert::assertSame(22, count($leadRows), 'Must generate 10 Part I + 12 Part II rows');
        $part1 = array_values(array_filter($leadRows, static fn (array $r): bool => $r['part_type'] === 'PART_I'));
        $part2 = array_values(array_filter($leadRows, static fn (array $r): bool => $r['part_type'] === 'PART_II'));
        TestAssert::assertSame(10, count($part1));
        TestAssert::assertSame(12, count($part2));

        // Check PIC mapping on Library (PIC-07) and Curriculum (PIC-02/06)
        $libRows = array_values(array_filter($part1, static fn (array $r): bool => $r['section_code'] === 'LIBRARY_CMO_22_S2021'));
        TestAssert::assertSame('PIC-07', $libRows[0]['pic_code']);

        // Update Lead Part I row -> Sibling inherits effective status + "Please refer to BSCS tool"
        $engine->updateInstrumentRow($leadId, 'ESTABLISHMENT', 'COMPLIED', 'https://drive.google.com/drive/folders/lead-sec', 'SEC verified', $actorId, false);
        $siblingRows = $engine->listInstrumentRows($siblingId);
        $sibEst = array_values(array_filter($siblingRows, static fn (array $r): bool => $r['section_code'] === 'ESTABLISHMENT'))[0];

        TestAssert::assertSame('COMPLIED', $sibEst['effective_status']);
        TestAssert::assertContains('Please refer to BSCS tool', (string) $sibEst['inheritance_note']);

        // Sibling keeps its own Drive URL without mutating Lead
        $engine->updateInstrumentRow($siblingId, 'ESTABLISHMENT', 'PENDING', 'https://drive.google.com/drive/folders/bsis-part1', 'Local folder link', $actorId, false);
        $sibEstAfter = array_values(array_filter($engine->listInstrumentRows($siblingId), static fn (array $r): bool => $r['section_code'] === 'ESTABLISHMENT'))[0];
        TestAssert::assertSame('https://drive.google.com/drive/folders/bsis-part1', $sibEstAfter['drive_url']);
        TestAssert::assertSame('COMPLIED', $sibEstAfter['effective_status']);

        // Abuse cases: self-parenting and 2-hop sibling chains rejected
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $engine->assignLeadApplication($leadId, $leadId),
            'cannot reference itself'
        );

        $thirdApp = $intake->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSEMC',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
        ], $actorId);
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $engine->assignLeadApplication((int) $thirdApp['application_id'], $siblingId),
            '1-level'
        );
    },
];
