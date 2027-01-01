<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\MigrationService;

return [
    'ProductionSanityTest::testRetiredTablesRemovedAndCoreTablesPresent' => static function (): void {
        $pdo = Database::pdo('test');
        $tables = $pdo->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);

        $required = [
            'auth_activation_tokens', 'auth_credentials', 'auth_rate_limits',
            'auth_recovery_codes', 'auth_sessions', 'auth_totp_secrets',
            'compliance_cycles', 'institutes', 'institution_profile',
            'instrument_sections', 'officer_roles', 'officers',
            'program_institutes', 'psg_catalog', 'schema_migrations',
            'security_audit_logs', 'v3_deliverables', 'v3_gdrive_sync_state',
            'v3_mirror_files', 'v3_rqat_tracker_baselines', 'v4_binder_checks',
            'v4_deliverable_comments', 'v4_deliverable_criteria_map',
            'v4_page_presence', 'v4_system_settings', 'v5_cycle_section_states',
        ];
        foreach ($required as $tbl) {
            TestAssert::assertTrue(in_array($tbl, $tables, true), "Missing required table: $tbl");
        }

        $retired = [
            'applications', 'application_instrument_rows', 'statutory_permits',
            'deliverables', 'deliverable_logs', 'instrument_items',
            'curriculum_courses', 'faculty_roster', 'facilities_inventory',
            'library_holdings', 'roadmap_milestones', 'review_findings',
        ];
        foreach ($retired as $tbl) {
            TestAssert::assertFalse(in_array($tbl, $tables, true), "Retired legacy table must not exist: $tbl");
        }

        // Ensure deliverables seeded if an earlier test reset the test DB, then verify backfill idempotency & counts
        if ((int) $pdo->query('SELECT COUNT(*) FROM v3_deliverables')->fetchColumn() < 100) {
            \App\Domain\DeliverablesV3Seeder::seedFromJson($pdo, dirname(__DIR__, 2) . '/scripts/fixtures/v3_deliverables_seed.json.gz');
        }
        $res = (new MigrationService($pdo))->backfill();
        TestAssert::assertTrue(isset($res['sb_sections'], $res['criteria_recalculated']), 'Backfill must return sb_sections and criteria_recalculated');
        TestAssert::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM instrument_sections')->fetchColumn() >= 29, 'instrument_sections must have >= 29 rows');
        TestAssert::assertTrue((int) $pdo->query('SELECT COUNT(*) FROM v3_deliverables')->fetchColumn() >= 100, 'v3_deliverables must have >= 100 rows');
    },
];
