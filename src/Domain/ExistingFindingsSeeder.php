<?php

declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class ExistingFindingsSeeder
{
    /**
     * @return array{applications: int, evaluations: int, findings: int, instrument_rows: int}
     */
    public static function seedFromJson(PDO $pdo, string $fixturePath): array
    {
        $raw = file_get_contents($fixturePath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read existing RQAT seed fixture.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $institutionId = (int) $pdo->query('SELECT institution_id FROM institution_profile ORDER BY institution_id ASC LIMIT 1')->fetchColumn();
        if ($institutionId <= 0) {
            throw new RuntimeException('Institution profile must be seeded before existing findings.');
        }

        $institutes = [];
        foreach ($pdo->query('SELECT code, institute_id FROM institutes')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $institutes[(string) $row['code']] = (int) $row['institute_id'];
        }

        $pics = [];
        foreach ($pdo->query('SELECT pic_code, officer_id, letter_ref FROM pic_deliverable_mappings')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $pics[(string) $row['pic_code']] = [
                'officer_id' => (int) $row['officer_id'],
                'letter_ref' => (string) $row['letter_ref'],
            ];
        }

        $sections = [];
        if ($pdo->query("SHOW TABLES LIKE 'instrument_sections'")->fetchColumn() !== false) {
            foreach ($pdo->query('SELECT section_code, section_id FROM instrument_sections')->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $sections[(string) $row['section_code']] = (int) $row['section_id'];
            }
        }

        $appIds = [];
        $evalCount = 0;
        $findingCount = 0;
        $rowCount = 0;

        $findAppStmt = $pdo->prepare('SELECT application_id FROM applications WHERE program_code = ? AND stage = ? LIMIT 1');
        $insAppStmt = $pdo->prepare(
            'INSERT INTO applications (institution_id, institute_id, program_code, program_title, cmo_basis, stage, status, lead_application_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
        );

        foreach ($data['applications'] ?? [] as $app) {
            $prog = (string) $app['program_code'];
            $stage = (string) ($app['stage'] ?? 'GP');
            $findAppStmt->execute([$prog, $stage]);
            $appId = (int) $findAppStmt->fetchColumn();
            if ($appId <= 0) {
                $instId = $institutes[(string) $app['institute_code']] ?? (int) reset($institutes);
                $leadCode = $app['lead_program_code'] ?? null;
                $leadId = ($leadCode !== null && isset($appIds[(string) $leadCode])) ? $appIds[(string) $leadCode] : null;
                $insAppStmt->execute([
                    $institutionId,
                    $instId,
                    $prog,
                    (string) $app['program_title'],
                    (string) $app['cmo_basis'],
                    $stage,
                    (string) ($app['status'] ?? 'HELD_IN_ABEYANCE'),
                    $leadId,
                ]);
                $appId = (int) $pdo->lastInsertId();
            }
            $appIds[$prog] = $appId;

            if ($sections !== []) {
                $insRowStmt = $pdo->prepare(
                    'INSERT IGNORE INTO application_instrument_rows (application_id, section_id, status, severity, drive_url, evidence_notes)
                     VALUES (?, ?, ?, ?, ?, ?)'
                );
                foreach ($app['instrument_rows'] ?? [] as $ir) {
                    $secId = $sections[(string) $ir['section_code']] ?? 0;
                    if ($secId > 0) {
                        $insRowStmt->execute([
                            $appId,
                            $secId,
                            (string) $ir['status'],
                            (string) $ir['severity'],
                            (string) $ir['drive_url'],
                            (string) $ir['evidence_notes'],
                        ]);
                        $rowCount++;
                    }
                }
            }

            $eval = $app['evaluation'] ?? null;
            if (is_array($eval) && $pdo->query("SHOW TABLES LIKE 'rqat_evaluations'")->fetchColumn() !== false) {
                $findEvalStmt = $pdo->prepare('SELECT evaluation_id FROM rqat_evaluations WHERE application_id = ? AND ched_reference_no = ? LIMIT 1');
                $findEvalStmt->execute([$appId, (string) $eval['ched_reference_no']]);
                $evalId = (int) $findEvalStmt->fetchColumn();
                if ($evalId <= 0) {
                    $creatorPic = $pics[(string) ($eval['created_by_pic'] ?? 'PIC-04')] ?? reset($pics);
                    $insEval = $pdo->prepare(
                        'INSERT INTO rqat_evaluations (application_id, ched_reference_no, evaluation_date, evaluators_list, overall_action, ched_errata_notes, created_by_officer_id)
                         VALUES (?, ?, ?, ?, ?, ?, ?)'
                    );
                    $insEval->execute([
                        $appId,
                        (string) $eval['ched_reference_no'],
                        (string) $eval['evaluation_date'],
                        (string) $eval['evaluators_list'],
                        (string) $eval['overall_action'],
                        (string) $eval['ched_errata_notes'],
                        (int) $creatorPic['officer_id'],
                    ]);
                    $evalId = (int) $pdo->lastInsertId();
                }
                $evalCount++;

                $insFind = $pdo->prepare(
                    'INSERT IGNORE INTO capa_findings
                        (evaluation_id, application_id, finding_code, instrument_part, page_citation, instrument_row_ref,
                         rqat_remark, atomic_deliverable, lead_pic_officer_id, joint_pic_officer_id, target_date,
                         directive_ref, gdrive_url)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
                );
                foreach ($eval['findings'] ?? [] as $f) {
                    $leadMap = $pics[(string) $f['lead_pic']] ?? reset($pics);
                    $jointCode = (string) ($f['joint_pic'] ?? '');
                    $jointId = ($jointCode !== '' && isset($pics[$jointCode])) ? $pics[$jointCode]['officer_id'] : null;
                    $insFind->execute([
                        $evalId,
                        $appId,
                        (string) $f['finding_code'],
                        (string) $f['instrument_part'],
                        (string) $f['page_citation'],
                        (string) $f['instrument_row_ref'],
                        (string) $f['rqat_remark'],
                        (string) $f['atomic_deliverable'],
                        (int) $leadMap['officer_id'],
                        $jointId,
                        (string) $f['target_date'],
                        (string) $leadMap['letter_ref'],
                        (string) $f['gdrive_url'],
                    ]);
                    $findingCount++;
                }
            }
        }

        return [
            'applications' => count($appIds),
            'evaluations' => $evalCount,
            'findings' => $findingCount,
            'instrument_rows' => $rowCount,
        ];
    }
}
