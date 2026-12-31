<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\RosterRepository;
use App\Domain\Seeder;

return [
    'RosterSeedTest::testIdempotentSeedMultiRoleDualHatAndBootstrapToken' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Database::ensureDatabase('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');

        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');

        $profilePath = 'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json';
        $psgPath = 'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json';

        $res1 = Seeder::seed($pdo, $profilePath, $psgPath, Env::get('BOOTSTRAP_ADMIN_LOGIN_ID', 'tigno.joshua.acts@gmail.com'));
        TestAssert::assertTrue(is_string($res1['bootstrap_token']) && strlen($res1['bootstrap_token']) >= 32, 'Bootstrap token must be emitted on initial seed');
        TestAssert::assertSame(0, (int) $pdo->query('SELECT COUNT(*) FROM auth_credentials')->fetchColumn(), 'Zero hardcoded passwords in auth_credentials');

        $tokRow = $pdo->query("SELECT officer_id, purpose, token_hash_sha256, consumed_at FROM auth_activation_tokens WHERE purpose = 'ACTIVATE' LIMIT 1")->fetch();
        TestAssert::assertTrue(is_array($tokRow), 'Activation token row must exist');
        TestAssert::assertSame(hash('sha256', (string) $res1['bootstrap_token']), (string) $tokRow['token_hash_sha256']);
        TestAssert::assertSame(null, $tokRow['consumed_at']);

        // Idempotent re-seed
        $res2 = Seeder::seed($pdo, $profilePath, $psgPath, Env::get('BOOTSTRAP_ADMIN_LOGIN_ID', 'tigno.joshua.acts@gmail.com'));
        $repo = new RosterRepository($pdo);
        $institutes = $repo->listInstitutes();
        TestAssert::assertSame(2, count($institutes), 'Must seed IICT and IMPS');

        $officers = $repo->listOfficersWithRoles();
        TestAssert::assertTrue(count($officers) >= 18, 'Must seed at least 18 ACTS officers');

        $picMappings = $repo->listPicMappings();
        TestAssert::assertSame(12, count($picMappings), 'Must seed all 12 PIC deliverable mappings');

        // Verify multi-role + dual-hat conflict keys without duplicate officer rows
        $tigno = $repo->findOfficerByName('TIGNO, JOSHUA');
        TestAssert::assertTrue($tigno !== null);
        TestAssert::assertTrue(in_array('SECRETARIAT', $tigno['roles'], true));
        TestAssert::assertTrue(in_array('MIS_ADMIN', $tigno['roles'], true));
        TestAssert::assertTrue(in_array('IICT_SECR', $tigno['dual_hat_conflict_keys'], true));

        $yamson = $repo->findOfficerByName('YAMSON, ROCLYN');
        TestAssert::assertTrue($yamson !== null);
        TestAssert::assertTrue(in_array('IICT_COCHAIR', $yamson['dual_hat_conflict_keys'], true));
        TestAssert::assertTrue(in_array('MIS_HEAD', $yamson['dual_hat_conflict_keys'], true));

        $caindoy = $repo->findOfficerByName('CAINDOY, VANESSA');
        TestAssert::assertTrue($caindoy !== null);
        TestAssert::assertSame(['PIC'], $caindoy['roles'], 'Idempotent re-seed must not duplicate NULL-scope officer_roles');
        TestAssert::assertTrue(in_array('REGISTRAR', $caindoy['dual_hat_conflict_keys'], true));
        TestAssert::assertTrue(in_array('NSTP', $caindoy['dual_hat_conflict_keys'], true));
        TestAssert::assertTrue(is_array($res2));
    },
];
