<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\CapaResubmissionService;
use App\Domain\HygieneScannerService;

return [
    'CapaResubmissionTest::testIngestionDirectivesHygieneAndGateCHardBlock' => static function (): void {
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

        $pdo->exec("INSERT INTO institution_profile (institution_code, institution_name, short_name, sec_reg_no) VALUES ('ACTS', 'ACTS College', 'ACTS', 'SEC-001')");
        $instId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO institutes (code, name) VALUES ('IICT', 'Institute of Information and Computing Technology')");
        $instituteId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'HELD_IN_ABEYANCE')");
        $appId = (int) $pdo->lastInsertId();

        $pdo->exec("INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys) VALUES ('Sec User', 'Secretariat Officer', $instituteId, '[]')");
        $secId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys) VALUES ('VPAA User', 'VPAA', $instituteId, '[]')");
        $vpaaId = (int) $pdo->lastInsertId();

        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rqat_capa_test_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $zeroPdf = $tmpDir . DIRECTORY_SEPARATOR . 'empty.pdf';
        file_put_contents($zeroPdf, '');
        $validPdf = $tmpDir . DIRECTORY_SEPARATOR . 'faculty_contract.pdf';
        file_put_contents($validPdf, "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\n%%EOF\n");

        try {
            $svc = new CapaResubmissionService($pdo, new HygieneScannerService());

            // 1. Story 7.1: Ingest evaluation + atomic findings + errata note
            $evalId = $svc->ingestEvaluation($appId, [
                'ched_reference_no' => 'CHED-NCR-2026-ABEY-019',
                'evaluation_date' => '2026-04-15',
                'evaluators_list' => 'Dr. A. Santos; Dr. B. Cruz',
                'overall_action' => 'HELD_IN_ABEYANCE',
                'ched_errata_notes' => 'Note: Evaluation closing paragraph referenced BSIT instead of BSCS.',
                'created_by' => $secId,
            ]);
            TestAssert::assertTrue($evalId > 0);

            $f1 = $svc->addFinding($evalId, $appId, [
                'finding_code' => 'F-01',
                'instrument_part' => 'PART_II',
                'page_citation' => 'Part II p. 4',
                'instrument_row_ref' => 'II.A.1 Faculty Contracts',
                'rqat_remark' => 'Missing notarized FT contract and 201 clearance',
                'atomic_deliverable' => 'Upload notarized FT contract for Lead Chair',
                'lead_pic_officer_id' => $secId,
                'joint_pic_officer_id' => $vpaaId,
                'target_date' => '2026-01-01', // overdue relative to current date
                'directive_ref' => 'ACTS-2026-LTR-001',
                'staged_file_path' => $zeroPdf,
                'gdrive_url' => 'https://drive.google.com/file/d/f01/view?usp=sharing',
                'viewer_access_verified' => 0,
            ]);

            // 2. Story 7.2: Draft -> Signed -> GDrive strict order + PIC directive + overdue check
            TestAssert::assertThrows(\RuntimeException::class, static function () use ($svc, $f1): void {
                $svc->advanceLifecycle($f1, 'SIGNED', 'DONE');
            }, 'LIFECYCLE_ORDER');

            $svc->advanceLifecycle($f1, 'DRAFT', 'DONE');
            $svc->advanceLifecycle($f1, 'SIGNED', 'DONE');
            $svc->advanceLifecycle($f1, 'GDRIVE', 'DONE');

            $directive = $svc->generatePicDirective($evalId, $secId);
            TestAssert::assertSame('ACTS-2026-LTR-001', $directive['directive_ref']);
            TestAssert::assertSame(1, count($directive['checklist']));
            TestAssert::assertSame(0, $directive['overdue_count']); // all 3 stages DONE

            // 3. Story 7.3 & 7.4: Staging hygiene flags 0-byte & unverified viewer, Gate C blocks export
            $hygiene = $svc->evaluateStagingHygiene($evalId);
            TestAssert::assertFalse($hygiene['passed']);
            TestAssert::assertTrue(count($hygiene['issues']) >= 2);

            $svc->recordMockWalkthrough($f1, 'NOT_COMPLIED', '0-byte PDF and Viewer access unverified');
            $gateBlocked = $svc->signGateCHardening($appId, $evalId, $vpaaId);
            TestAssert::assertSame('BLOCKED', $gateBlocked['status']);

            TestAssert::assertThrows(\RuntimeException::class, static function () use ($svc, $appId, $evalId): void {
                $svc->exportResubmissionPacket($appId, $evalId);
            }, 'GATE_C_BLOCKED');

            // 4. Remediate staging & mock walkthrough -> Gate C SIGNED_READY -> Export succeeds
            $svc->updateFindingStaging($f1, $validPdf, 'https://drive.google.com/file/d/f01/view?usp=sharing', true);
            $svc->recordMockWalkthrough($f1, 'COMPLIED', 'Verified valid PDF and Viewer link');
            $gateReady = $svc->signGateCHardening($appId, $evalId, $vpaaId);
            TestAssert::assertSame('SIGNED_READY', $gateReady['status']);

            $packet = $svc->exportResubmissionPacket($appId, $evalId);
            TestAssert::assertContains('CHED-NCR-2026-ABEY-019', $packet['cover_letter']);
            TestAssert::assertContains('BSIT instead of BSCS', $packet['cover_letter']);
            TestAssert::assertContains('Omnibus Affidavit', $packet['omnibus_affidavit']);
            TestAssert::assertSame(1, count($packet['access_directory']));
            TestAssert::assertSame('II.A.1 Faculty Contracts', $packet['instrument_documents_required'][0]['instrument_row_ref']);
        } finally {
            if (file_exists($zeroPdf)) {
                unlink($zeroPdf);
            }
            if (file_exists($validPdf)) {
                unlink($validPdf);
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    },
];
