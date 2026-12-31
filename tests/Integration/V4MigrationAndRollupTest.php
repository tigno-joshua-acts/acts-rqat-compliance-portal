<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Migrator;
use App\Domain\DeliverablesV3Seeder;
use App\Domain\InstrumentEngineService;
use App\Domain\V4MigrationService;

return [
    'V4MigrationAndRollupTest::testV4SchemaMigrationAndIdempotentBackfill' => static function (): void {
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $migDir = dirname(__DIR__, 2) . '/sql/migrations';

        Migrator::migrate($pdo, $migDir);

        $tables = $pdo->query(
            'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName)
        )->fetchAll(PDO::FETCH_COLUMN);

        foreach (['v4_deliverable_criteria_map', 'v4_deliverable_comments', 'v4_page_presence'] as $t) {
            TestAssert::assertTrue(in_array($t, $tables, true), "Missing V4 table: $t");
        }

        $colCheck = static function (string $table, string $col) use ($pdo, $dbName): bool {
            $stmt = $pdo->prepare(
                'SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?'
            );
            $stmt->execute([$dbName, $table, $col]);
            return (int) $stmt->fetchColumn() > 0;
        };

        TestAssert::assertTrue($colCheck('auth_sessions', 'totp_state'), 'auth_sessions.totp_state missing');
        foreach (['task_type', 'v4_status', 'row_version', 'co_owner_officer_id', 'reassignment_requested_to_officer_id', 'reassignment_reason', 'completion_note'] as $col) {
            TestAssert::assertTrue($colCheck('v3_deliverables', $col), "v3_deliverables.$col missing");
        }
        foreach (['is_auto_calculated', 'row_version'] as $col) {
            TestAssert::assertTrue($colCheck('application_instrument_rows', $col), "application_instrument_rows.$col missing");
        }

        // Seed canonical sections & deliverables, then run V4MigrationService::backfill()
        $schemaPath = dirname(__DIR__, 3) . '/.agents/skills/ched-rqat-baseline/references/ched_instrument_schema.json';
        if (file_exists($schemaPath)) {
            (new InstrumentEngineService($pdo))->seedCanonicalSections($schemaPath);
        }
        DeliverablesV3Seeder::seedFromJson(
            $pdo,
            dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz'
        );

        $stats1 = (new V4MigrationService($pdo))->backfill();
        TestAssert::assertTrue(($stats1['sb_sections'] ?? 0) >= 7, 'Must ensure SB-01..SB-07 sections exist');
        $totalMapped = (int) $pdo->query('SELECT COUNT(*) FROM v4_deliverable_criteria_map')->fetchColumn();
        TestAssert::assertTrue($totalMapped >= 140, 'Must map deliverables across BSCS/BSEMC/BSIS criteria');

        // Idempotent repeat
        $countBefore = (int) $pdo->query('SELECT COUNT(*) FROM v4_deliverable_criteria_map')->fetchColumn();
        (new V4MigrationService($pdo))->backfill();
        $countAfter = (int) $pdo->query('SELECT COUNT(*) FROM v4_deliverable_criteria_map')->fetchColumn();
        TestAssert::assertSame($countBefore, $countAfter, 'V4 backfill must be idempotent');

        // Verify INSTITUTIONAL deliverable expanded to all 3 programs
        $instMapped = (int) $pdo->query(
            "SELECT COUNT(DISTINCT m.program_code)
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE d.program_scope = 'INSTITUTIONAL'"
        )->fetchColumn();
        TestAssert::assertSame(3, $instMapped, 'INSTITUTIONAL deliverables must map to BSCS, BSEMC, and BSIS');
    },
];
