<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Migrator;

return [
    'MigrationTest::testCleanApplyIdempotentRepeatDriftAndOfficerFk' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';

        $dbName = Database::databaseName('test');
        Database::ensureDatabase('test');
        $pdo = Database::pdo('test');

        // Clean slate for test DB
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

        $migDir = dirname(__DIR__, 2) . '/sql/migrations';
        $applied1 = Migrator::migrate($pdo, $migDir);
        TestAssert::assertTrue(count($applied1) >= 1, 'Initial migration must apply at least 1 SQL file');

        $expectedTables = [
            'schema_migrations',
            'institutes',
            'officers',
            'officer_roles',
            'pic_deliverable_mappings',
            'auth_credentials',
            'auth_activation_tokens',
            'auth_totp_secrets',
            'auth_recovery_codes',
            'auth_rate_limits',
            'auth_sessions',
            'security_audit_logs',
            'institution_profile',
            'statutory_permits',
            'applications',
            'application_payments_bonds',
        ];
        $actualTables = $pdo->query("SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = " . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($expectedTables as $et) {
            TestAssert::assertTrue(in_array($et, $actualTables, true), "Missing table: $et");
        }

        // Repeat run applies 0 migrations
        $applied2 = Migrator::migrate($pdo, $migDir);
        TestAssert::assertSame([], $applied2, 'Repeat migration run must apply 0 files');

        // Drift detection
        $pdo->exec("UPDATE schema_migrations SET checksum_sha256 = '0000000000000000000000000000000000000000000000000000000000000000' LIMIT 1");
        TestAssert::assertThrows(RuntimeException::class, static function () use ($pdo, $migDir): void {
            Migrator::migrate($pdo, $migDir);
        }, 'Checksum drift');

        // Restore valid checksum for downstream tests
        $sqlPath = $migDir . '/001_epic1_governance_and_auth.sql';
        $hash = hash_file('sha256', $sqlPath);
        $stmt = $pdo->prepare('UPDATE schema_migrations SET checksum_sha256 = ? WHERE version_name = ?');
        $stmt->execute([$hash, '001_epic1_governance_and_auth.sql']);

        // ON DELETE RESTRICT protects officer with role assignment
        $pdo->exec("INSERT INTO institutes (code, name) VALUES ('TEST_INST', 'Test Institute')");
        $instId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active) VALUES ('TEST, OFFICER', 'Chair', $instId, '[]', 1)");
        $offId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO officer_roles (officer_id, role_code) VALUES ($offId, 'PIC')");

        TestAssert::assertThrows(PDOException::class, static function () use ($pdo, $offId): void {
            $pdo->exec("DELETE FROM officers WHERE officer_id = $offId");
        });

        // Clean up test rows
        $pdo->exec("DELETE FROM officer_roles WHERE officer_id = $offId");
        $pdo->exec("DELETE FROM officers WHERE officer_id = $offId");
        $pdo->exec("DELETE FROM institutes WHERE institute_id = $instId");
    },
];
