<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Migrator;
use App\Domain\ApplicationIntakeService;
use App\Domain\InstitutionGovernanceService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;

return [
    'GovernanceIntakeTest::testPermitsSignatoryModalityGuardrailsAndFeeBondHold' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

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

        $gov = new InstitutionGovernanceService($pdo);
        $profile = $gov->getProfile();
        $instId = (int) $profile['institution_id'];

        // Provisional LGU occupancy letter must be flagged STATUTORY_BLOCKER (SB-03)
        $gov->updateProfile($instId, 'SEC-12345', true, 'TCT', null, 'PROV-2026', 'GAGTAN, JOVENCIO', 'BOT-RES-2026-01');
        $lguStatus = $gov->upsertPermit($instId, 'LGU_EDUC_OCCUPANCY', 'PROV-LETTER-01', true, '2026-01-15', null, 'Provisional engineering letter', '2026-12-30');
        TestAssert::assertSame('STATUTORY_BLOCKER', $lguStatus);
        $readiness1 = $gov->evaluateReadiness('2026-12-30');
        TestAssert::assertFalse($readiness1['ready']);

        // Verify all 5 permits with non-provisional, unexpired records
        $gov->upsertPermit($instId, 'SEC', 'SEC-12345', false, '2010-05-01', null, 'Tertiary purpose verified', '2026-12-30');
        $gov->upsertPermit($instId, 'TCT_OR_LEASE', 'TCT-9988', false, '2015-01-10', null, 'Owned campus', '2026-12-30');
        $gov->upsertPermit($instId, 'LGU_EDUC_OCCUPANCY', 'OCC-EDUC-2026', false, '2026-02-01', null, 'Educational occupancy', '2026-12-30');
        $gov->upsertPermit($instId, 'FSIC', 'FSIC-2026-88', false, '2026-03-01', '2027-03-01', 'Active FSIC', '2026-12-30');
        $gov->upsertPermit($instId, 'SANITARY', 'SAN-2026-12', false, '2026-03-01', '2027-03-01', 'Active Sanitary', '2026-12-30');
        $readiness2 = $gov->evaluateReadiness('2026-12-30');
        TestAssert::assertTrue($readiness2['ready'], 'All verified non-provisional permits must clear blockers');

        // Modality guardrails & Lead-vs-Sibling Part I inheritance
        $intake = new ApplicationIntakeService($pdo);
        $catalog = $intake->loadPsgCatalog();
        TestAssert::assertSame(7, count($catalog), 'Must load 7 pre-loaded PSGs');

        $roster = new RosterRepository($pdo);
        $institutes = $roster->listInstitutes();
        $iictId = 0;
        foreach ($institutes as $inst) {
            if ($inst['code'] === 'IICT') {
                $iictId = (int) $inst['institute_id'];
            }
        }
        $tigno = $roster->findOfficerByName('TIGNO, JOSHUA');
        TestAssert::assertTrue($tigno !== null);
        $actorId = (int) $tigno['officer_id'];

        // Startup GP ODEL (>= 51%) without residential GR/COPC must hard-block
        TestAssert::assertThrows(InvalidArgumentException::class, static function () use ($intake, $instId, $iictId, $actorId): void {
            $intake->createApplication($instId, [
                'institute_id' => $iictId,
                'program_code' => 'BSCS',
                'stage' => 'GP',
                'modality' => 'ODEL',
                'online_ratio' => 60,
                'has_existing_residential_gr_or_copc' => false,
            ], $actorId);
        }, 'STATUTORY_BLOCKER');

        // BLENDED > 50% rejected
        TestAssert::assertThrows(InvalidArgumentException::class, static function () use ($intake, $instId, $iictId, $actorId): void {
            $intake->createApplication($instId, [
                'institute_id' => $iictId,
                'program_code' => 'BSCS',
                'stage' => 'GP',
                'modality' => 'BLENDED',
                'online_ratio' => 55,
            ], $actorId);
        }, '1% to 50%');

        // Valid BLENDED BSCS Lead + BSIS Sibling + CHED fee/bond Gate 4 hold
        $bscs = $intake->createApplication($instId, [
            'institute_id' => $iictId,
            'program_code' => 'BSCS',
            'stage' => 'GP',
            'modality' => 'BLENDED',
            'online_ratio' => 40,
            'lab_shop_ojt_onsite' => true,
            'chedro_notice_date' => '2026-11-15',
            'target_opening_date' => '2027-01-15',
            'hard_deadline' => '2027-01-05',
        ], $actorId);
        TestAssert::assertSame([], $bscs['warnings']);

        $bsis = $intake->createApplication($instId, [
            'institute_id' => $iictId,
            'program_code' => 'BSIS',
            'stage' => 'GP',
            'modality' => 'ONSITE',
            'online_ratio' => 0,
            'lead_application_id' => $bscs['application_id'],
        ], $actorId);

        $apps1 = $intake->listApplicationsWithPayments('2026-12-30');
        TestAssert::assertSame(2, count($apps1));
        TestAssert::assertTrue($apps1[0]['gate4_payment_hold'], 'Unverified fees must keep Gate 4 payment hold');
        TestAssert::assertSame('BSCS', $apps1[1]['lead_program_code']);

        // Verify all 3 fee/bond items for BSCS -> clears Gate 4 payment hold
        $intake->recordPaymentVerification($bscs['application_id'], 'APPLICATION_FEE', 'OR-8000-01', '', '2026-12-20', true);
        $intake->recordPaymentVerification($bscs['application_id'], 'INSPECTION_FEE', 'OR-15000-01', '', '2026-12-20', true);
        $intake->recordPaymentVerification($bscs['application_id'], 'SCHOOL_BOND', 'OR-BOND-100K', 'CHEDRO-BOND-CONF-2026', '2026-12-20', true);

        $apps2 = $intake->listApplicationsWithPayments('2026-12-30');
        TestAssert::assertFalse($apps2[0]['gate4_payment_hold'], 'Verified fees & bond must clear Gate 4 payment hold');
        TestAssert::assertTrue($bsis['application_id'] > $bscs['application_id']);
    },
];
