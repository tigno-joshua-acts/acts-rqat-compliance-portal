<?php

declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\CurriculumService;
use App\Domain\ObeIprService;

return [
    'ObtlObeIprTest::testFourYearObtlSixDeliverablesAndIprManual' => static function (): void {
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

        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSCS', 'BSCS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
        $bscsId = (int) $pdo->lastInsertId();
        $pdo->exec("INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status) VALUES ($instId, $instituteId, 'BSIS', 'BSIS', 'CMO No. 25, s. 2015', 'GP', 'DRAFT')");
        $bsisId = (int) $pdo->lastInsertId();

        $currSvc = new CurriculumService($pdo);
        $y1Id = $currSvc->addCourse($bscsId, ['year_level' => 1, 'semester' => '1', 'course_code' => 'CC101', 'course_title' => 'Intro to Computing', 'course_cluster' => 'PSG_CORE', 'lec_units' => 2, 'lab_units' => 1]);
        $y2Id = $currSvc->addCourse($bscsId, ['year_level' => 2, 'semester' => '1', 'course_code' => 'CC201', 'course_title' => 'Data Structures', 'course_cluster' => 'PSG_CORE', 'lec_units' => 2, 'lab_units' => 1]);
        $y3Id = $currSvc->addCourse($bscsId, ['year_level' => 3, 'semester' => '1', 'course_code' => 'CS301', 'course_title' => 'Operating Systems', 'course_cluster' => 'PSG_CORE', 'lec_units' => 3, 'lab_units' => 0]);
        $y4Id = $currSvc->addCourse($bscsId, ['year_level' => 4, 'semester' => '1', 'course_code' => 'CS401', 'course_title' => 'CS Thesis 1', 'course_cluster' => 'THESIS_CAPSTONE', 'lec_units' => 3, 'lab_units' => 0]);

        $obeSvc = new ObeIprService($pdo);

        // Link Course-to-PO I/P/D
        $obeSvc->upsertPoMap($bscsId, $y1Id, 'PO-01', 'I');
        $obeSvc->upsertPoMap($bscsId, $y2Id, 'PO-01', 'P');
        $obeSvc->upsertPoMap($bscsId, $y3Id, 'PO-01', 'P');
        $obeSvc->upsertPoMap($bscsId, $y4Id, 'PO-01', 'D');

        // Incomplete OBTLP on Year 1 (missing rubric & signature & mismatch) and missing Year 2-4
        $obeSvc->upsertObtl($bscsId, $y1Id, [
            'po_mapped' => 1,
            'performance_indicators_aligned' => 1,
            'rubrics_attached' => 0,
            'prepared_by_name' => 'Prof. Cruz',
            'prepared_by_signed' => 0,
            'content_matches_title' => 0,
            'drive_url' => 'https://drive.google.com/file/d/obtl-y1',
        ]);

        $obtlEvalBad = $obeSvc->evaluateObtl($bscsId);
        TestAssert::assertFalse($obtlEvalBad['passed']);
        $obtlCodes = implode(' | ', array_column($obtlEvalBad['deficiencies'], 'code'));
        TestAssert::assertContains('OBTL_MISSING_RUBRICS', $obtlCodes);
        TestAssert::assertContains('OBTL_BLANK_SIGNATURE', $obtlCodes);
        TestAssert::assertContains('OBTL_TITLE_MISMATCH', $obtlCodes);
        TestAssert::assertContains('OBTL_4YR_INCOMPLETE', $obtlCodes);

        // Complete all 4 years
        foreach ([$y1Id, $y2Id, $y3Id, $y4Id] as $cid) {
            $obeSvc->upsertObtl($bscsId, $cid, [
                'po_mapped' => 1,
                'performance_indicators_aligned' => 1,
                'rubrics_attached' => 1,
                'prepared_by_name' => 'Prof. Cruz',
                'prepared_by_signed' => 1,
                'content_matches_title' => 1,
                'drive_url' => 'https://drive.google.com/file/d/obtl-' . $cid,
            ]);
        }
        $obtlEvalOk = $obeSvc->evaluateObtl($bscsId);
        TestAssert::assertTrue($obtlEvalOk['passed'], json_encode($obtlEvalOk['deficiencies']));

        // 6 OBE/ISA deliverables + anti-shared-draft across programs
        $bscsDelivs = $obeSvc->ensureDeliverables($bscsId);
        TestAssert::assertSame(6, count($bscsDelivs));
        $obeSvc->ensureDeliverables($bsisId);

        $assessId = 0;
        foreach ($bscsDelivs as $d) {
            if ($d['deliverable_code'] === 'PROGRAM_ASSESSMENT_SYSTEM') {
                $assessId = (int) $d['deliverable_id'];
            }
            $obeSvc->updateDeliverable($bscsId, (string) $d['deliverable_code'], [
                'status' => 'COMPLIED',
                'drive_url' => 'https://drive.google.com/file/d/bscs-' . $d['deliverable_code'],
                'content_fingerprint' => 'fp-bscs-' . $d['deliverable_code'],
                'cqi_calendar_present' => $d['deliverable_code'] === 'PROGRAM_CQI_MANUAL' ? 1 : 0,
                'linked_assessment_deliverable_id' => $d['deliverable_code'] === 'PROGRAM_CQI_MANUAL' ? $assessId : null,
            ]);
        }

        // BSIS reuses the exact same Assessment System URL as BSCS -> must flag OBE_SHARED_DRAFT
        $obeSvc->updateDeliverable($bsisId, 'PROGRAM_ASSESSMENT_SYSTEM', [
            'status' => 'COMPLIED',
            'drive_url' => 'https://drive.google.com/file/d/bscs-PROGRAM_ASSESSMENT_SYSTEM',
            'content_fingerprint' => 'fp-bscs-PROGRAM_ASSESSMENT_SYSTEM',
        ]);
        $bsisEval = $obeSvc->evaluateObeIpr($bsisId);
        TestAssert::assertFalse($bsisEval['passed']);
        $bsisCodes = implode(' | ', array_column($bsisEval['deficiencies'], 'code'));
        TestAssert::assertContains('OBE_SHARED_DRAFT', $bsisCodes);

        // Give BSIS its own program-specific Assessment System URL
        $obeSvc->updateDeliverable($bsisId, 'PROGRAM_ASSESSMENT_SYSTEM', [
            'status' => 'COMPLIED',
            'drive_url' => 'https://drive.google.com/file/d/bsis-PROGRAM_ASSESSMENT_SYSTEM',
            'content_fingerprint' => 'fp-bsis-PROGRAM_ASSESSMENT_SYSTEM',
        ]);

        // Complete BOT-approved IPR Manual for BSCS
        $obeSvc->upsertIprManual($bscsId, [
            'bot_resolution_no' => 'BOT-RES-2026-09',
            'president_signed' => 1,
            'toc_clean' => 1,
            'disclosure_forms_attached' => 1,
            'open_source_cc_rules_present' => 1,
            'drive_url' => 'https://drive.google.com/file/d/ipr-bscs',
        ]);
        $bscsObeEval = $obeSvc->evaluateObeIpr($bscsId);
        TestAssert::assertTrue($bscsObeEval['passed'], json_encode($bscsObeEval['deficiencies']));
    },
];
