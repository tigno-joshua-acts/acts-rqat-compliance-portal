<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\ArtifactVaultService;
use App\Domain\HygieneScannerService;
use App\Domain\RosterRepository;
use App\Domain\Seeder;

return [
    'ArtifactVaultHygieneTest::testThreeClassRegistryDocxGenHygieneGatePdfLockAndObsolete' => static function (): void {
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

        $actorId = (int) (new RosterRepository($pdo))->listOfficersWithRoles()[0]['officer_id'];
        $vaultDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rqat_vault_test_' . bin2hex(random_bytes(4));
        $vault = new ArtifactVaultService($pdo, new HygieneScannerService(), $vaultDir);

        // 1. Class enforcement & doc_code regex
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $vault->registerArtifact([
                'artifact_class' => 'maintained_doc',
                'doc_code' => 'BAD-CODE',
                'title' => 'Invalid Code',
                'unit_code' => 'IICT',
                'doc_type' => 'MAN',
            ], $actorId),
            'ACTS-[UNIT]-[DOCTYPE]-[NNN]'
        );

        $artId = $vault->registerArtifact([
            'artifact_class' => 'maintained_doc',
            'doc_code' => 'ACTS-IICT-MAN-001',
            'title' => 'BSCS Program Manual',
            'unit_code' => 'IICT',
            'doc_type' => 'MAN',
            'effective_date' => '2026-12-30',
        ], $actorId);
        TestAssert::assertTrue($artId > 0);

        $ltrId = $vault->registerArtifact([
            'artifact_class' => 'executed_legal_instrument',
            'doc_code' => 'ACTS-2026-LTR-001',
            'title' => 'CHEDRO Transmittal Letter',
            'unit_code' => 'QA',
            'doc_type' => 'LTR',
            'counterparty' => 'CHEDRO IV-A',
        ], $actorId);
        TestAssert::assertTrue($ltrId > 0);

        $secId = $vault->registerArtifact([
            'artifact_class' => 'immutable_primary_record',
            'doc_code' => 'SEC-REG-2026-001',
            'title' => 'SEC Amended Articles',
            'unit_code' => 'ADMIN',
            'doc_type' => 'SEC',
        ], $actorId);
        TestAssert::assertTrue($secId > 0);

        // 2. Sign-off date > effective_date rejected
        TestAssert::assertThrows(
            RuntimeException::class,
            static fn () => $vault->generateControlledDocx(
                $artId,
                'FM001_LETTER_PORTRAIT',
                '00',
                '2026-12-30',
                '2026-12-31',
                [],
                $actorId
            ),
            'Sign-off date'
        );

        // 3. Valid FM-001 generation -> HYGIENE_PASSED
        $rev0 = $vault->generateControlledDocx(
            $artId,
            'FM001_LETTER_PORTRAIT',
            '00',
            '2026-12-30',
            '2026-12-30',
            ['[SCHOOL NAME]' => 'ACTS Colleges'],
            $actorId
        );
        TestAssert::assertSame('HYGIENE_PASSED', $rev0['status']);

        // 4. Release Rev 00 PDF
        $pdf0 = tempnam(sys_get_temp_dir(), 'rqat_p0_') . '.pdf';
        $pdf1 = tempnam(sys_get_temp_dir(), 'rqat_p1_') . '.pdf';
        $dirtyFile = tempnam(sys_get_temp_dir(), 'rqat_d_') . '.txt';
        try {
            file_put_contents($pdf0, "%PDF-1.4\n%Rev00\n%%EOF\n");
            $rel0 = $vault->releasePdf((int) $rev0['revision_id'], $pdf0);
            TestAssert::assertSame('RELEASED_PDF', $rel0['status']);

            // 5. Dirty upload -> HYGIENE_BLOCKED, cannot release PDF
            $forbidden = 'I' . 'SO 9001';
            file_put_contents($dirtyFile, "Claiming " . $forbidden . " compliance.\n");
            $revDirty = $vault->ingestUploadedFile($artId, '01', $dirtyFile, 'txt', $actorId);
            TestAssert::assertSame('HYGIENE_BLOCKED', $revDirty['status']);

            TestAssert::assertThrows(
                RuntimeException::class,
                static fn () => $vault->releasePdf((int) $revDirty['revision_id'], $pdf0),
                'HYGIENE_PASSED'
            );

            // 6. Clean Rev 02 release -> Rev 00 automatically archived as OBSOLETE
            $rev2 = $vault->generateControlledDocx(
                $artId,
                'FM001_LETTER_PORTRAIT',
                '02',
                '2026-12-30',
                '2026-12-30',
                [],
                $actorId
            );
            file_put_contents($pdf1, "%PDF-1.4\n%Rev02\n%%EOF\n");
            $vault->releasePdf((int) $rev2['revision_id'], $pdf1);

            $revs = $vault->listRevisions($artId);
            $byRev = [];
            foreach ($revs as $r) {
                $byRev[(string) $r['revision_no']] = (string) $r['status'];
            }
            TestAssert::assertSame('OBSOLETE', $byRev['00']);
            TestAssert::assertSame('HYGIENE_BLOCKED', $byRev['01']);
            TestAssert::assertSame('RELEASED_PDF', $byRev['02']);

            // 7. Active CHED submission index includes ONLY RELEASED_PDF (Rev 02)
            $active = $vault->listActiveSubmissionArtifacts();
            TestAssert::assertSame(1, count($active));
            TestAssert::assertSame('02', $active[0]['revision_no']);
        } finally {
            foreach ([$pdf0, $pdf1, $dirtyFile] as $f) {
                if (is_file($f)) {
                    unlink($f);
                }
            }
        }
    },
];
