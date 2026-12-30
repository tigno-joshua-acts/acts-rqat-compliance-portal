<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ApplicationIntakeService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\InstrumentEngineService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;

return [
    'InstrumentBlockersOverlaysTest::testStatutoryBlockersSeveritySplitAndSasPracticumOverlays' => static function (): void {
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
        $iictId = (int) $pdo->query("SELECT institute_id FROM institutes WHERE code = 'IICT'")->fetchColumn();
        $actorId = (int) $roster->listOfficersWithRoles()[0]['officer_id'];
        $institutionId = (int) $pdo->query('SELECT institution_id FROM institution_profile LIMIT 1')->fetchColumn();

        $gov = new InstitutionGovernanceService($pdo);
        $gov->updateProfile($institutionId, 'SEC-123', true, 'TCT', null, 'OCC-2026-01', 'GAGTAN, JOVENCIO', 'BSC-01');
        $gov->upsertPermit($institutionId, 'SEC', 'SEC-123', false, '2020-01-01', null, '');
        $gov->upsertPermit($institutionId, 'TCT_OR_LEASE', 'TCT-01', false, '2020-01-01', null, '');
        // Provisional LGU permit -> must force SB-03 BLOCKED even if someone tries to clear SB-04..SB-07
        $gov->upsertPermit($institutionId, 'LGU_EDUC_OCCUPANCY', 'PROV-01', true, '2026-01-01', '2027-01-01', '');

        $intake = new ApplicationIntakeService($pdo);
        $gpApp = $intake->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSCS',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
        ], $actorId);
        $gpId = (int) $gpApp['application_id'];

        $engine = new InstrumentEngineService($pdo);
        $engine->ensureApplicationInstrument($gpId);
        $blockers = $engine->listStatutoryBlockers($gpId);
        TestAssert::assertSame(7, count($blockers), 'Must initialize all 7 statutory blockers SB-01..SB-07');

        $sb03 = array_values(array_filter($blockers, static fn (array $b): bool => $b['blocker_code'] === 'SB-03'))[0];
        TestAssert::assertSame('BLOCKED', $sb03['effective_status'], 'Provisional LGU permit must force SB-03 BLOCKED');

        // Clear LGU permit + SB-04..SB-07
        $gov->upsertPermit($institutionId, 'LGU_EDUC_OCCUPANCY', 'OCC-2026-01', false, '2026-01-01', '2030-01-01', '');
        foreach (['SB-04', 'SB-05', 'SB-06', 'SB-07'] as $sbCode) {
            $engine->updateStatutoryBlocker($gpId, $sbCode, 'CLEARED', 'https://drive.google.com/file/d/sb', $actorId);
        }

        // Verify supplemental SAS + GP Practicum checks
        $checks = $engine->listSupplementalChecks($gpId);
        $codes = array_column($checks, 'check_code');
        TestAssert::assertTrue(in_array('SAS_RA_10173_DPO', $codes, true));
        TestAssert::assertTrue(in_array('SAS_RA_11313_CODI', $codes, true));
        TestAssert::assertTrue(in_array('SAS_RA_11036_MENTAL', $codes, true));
        TestAssert::assertTrue(in_array('SAS_CLINIC_9PM_MOAS', $codes, true));
        TestAssert::assertTrue(in_array('OJT_GP_LOIS_IAB', $codes, true));

        // Mark all 22 rows COMPLIED, except add a QA_ADVISORY on LIBRARY_CMO_22_S2021 (should NOT block Gate 4)
        foreach ($engine->listInstrumentRows($gpId) as $r) {
            $sev = $r['section_code'] === 'LIBRARY_CMO_22_S2021' ? 'QA_ADVISORY' : 'NONE';
            $engine->updateInstrumentRow($gpId, (string) $r['section_code'], 'COMPLIED', null, 'Verified', $actorId, false, $sev);
        }

        // Supplemental checks still PENDING -> flags CMO_DEFICIENCY and blocks Gate 4
        $readinessBefore = $engine->evaluateReadiness($gpId);
        TestAssert::assertFalse($readinessBefore['gate4_eligible']);
        TestAssert::assertTrue(count($readinessBefore['cmo_deficiencies']) > 0);
        TestAssert::assertSame(1, count($readinessBefore['qa_advisories']));

        // Complete required GP supplemental checks -> Gate 4 becomes eligible even with QA_ADVISORY present
        foreach ($checks as $chk) {
            if (in_array($chk['required_stage'], ['ALL', 'GP'], true)) {
                $engine->updateSupplementalCheck($gpId, (string) $chk['check_code'], 'COMPLIED', 'https://drive.google.com/file/d/ok', $actorId);
            }
        }
        $readinessAfter = $engine->evaluateReadiness($gpId);
        TestAssert::assertTrue($readinessAfter['gate4_eligible'], 'Gate 4 must be eligible when SB-01..07 cleared, 22 rows complied, and GP supplemental checks complied, despite QA_ADVISORY');
        TestAssert::assertSame(1, count($readinessAfter['qa_advisories']));

        // GR stage requires OJT_GR_MOAS_INSURANCE
        $grApp = $intake->createApplication($institutionId, [
            'institute_id' => $iictId,
            'program_code' => 'BSIS',
            'stage' => 'GR',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
        ], $actorId);
        $grId = (int) $grApp['application_id'];
        $engine->ensureApplicationInstrument($grId);
        $grReadiness = $engine->evaluateReadiness($grId);
        TestAssert::assertFalse($grReadiness['gate4_eligible']);
    },
];
