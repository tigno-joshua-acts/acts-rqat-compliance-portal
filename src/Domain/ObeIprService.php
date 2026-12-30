<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class ObeIprService
{
    public const DELIVERABLE_CODES = [
        'PROGRAM_OUTCOMES',
        'CURRICULUM_MAP_IPD',
        'PERFORMANCE_INDICATORS',
        'OBTLP_SET',
        'PROGRAM_ASSESSMENT_SYSTEM',
        'PROGRAM_CQI_MANUAL',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function upsertPoMap(int $applicationId, int $courseId, string $poCode, string $level): void
    {
        $code = strtoupper(trim($poCode));
        $lvl = strtoupper(trim($level));
        if ($code === '' || !in_array($lvl, ['I', 'P', 'D'], true)) {
            throw new InvalidArgumentException('Valid PO code and level (I, P, D) are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO curriculum_po_maps (application_id, course_id, po_code, level)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE level = VALUES(level)'
        );
        $stmt->execute([$applicationId, $courseId, $code, $lvl]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPoMaps(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT m.po_map_id, m.course_id, c.course_code, m.po_code, m.level
             FROM curriculum_po_maps m
             JOIN curriculum_courses c ON c.course_id = m.course_id
             WHERE m.application_id = ?
             ORDER BY c.year_level ASC, c.course_code ASC, m.po_code ASC'
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertObtl(int $applicationId, int $courseId, array $input): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO obtl_syllabi
             (application_id, course_id, po_mapped, performance_indicators_aligned, rubrics_attached,
              prepared_by_name, prepared_by_signed, content_matches_title, drive_url, regional_rollout_override_note)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                po_mapped = VALUES(po_mapped),
                performance_indicators_aligned = VALUES(performance_indicators_aligned),
                rubrics_attached = VALUES(rubrics_attached),
                prepared_by_name = VALUES(prepared_by_name),
                prepared_by_signed = VALUES(prepared_by_signed),
                content_matches_title = VALUES(content_matches_title),
                drive_url = VALUES(drive_url),
                regional_rollout_override_note = VALUES(regional_rollout_override_note)'
        );
        $stmt->execute([
            $applicationId,
            $courseId,
            !empty($input['po_mapped']) ? 1 : 0,
            !empty($input['performance_indicators_aligned']) ? 1 : 0,
            !empty($input['rubrics_attached']) ? 1 : 0,
            trim((string) ($input['prepared_by_name'] ?? '')),
            !empty($input['prepared_by_signed']) ? 1 : 0,
            !empty($input['content_matches_title']) ? 1 : 0,
            trim((string) ($input['drive_url'] ?? '')),
            trim((string) ($input['regional_rollout_override_note'] ?? '')),
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listObtl(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT c.course_id, c.year_level, c.semester, c.course_code, c.course_title,
                    o.obtl_id, o.po_mapped, o.performance_indicators_aligned, o.rubrics_attached,
                    o.prepared_by_name, o.prepared_by_signed, o.content_matches_title,
                    o.drive_url, o.regional_rollout_override_note
             FROM curriculum_courses c
             LEFT JOIN obtl_syllabi o ON o.course_id = c.course_id
             WHERE c.application_id = ?
             ORDER BY c.year_level ASC, c.course_code ASC'
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, course_code: string, message: string}>}
     */
    public function evaluateObtl(int $applicationId): array
    {
        $rows = $this->listObtl($applicationId);
        $poCountsStmt = $this->pdo->prepare('SELECT course_id, COUNT(*) AS cnt FROM curriculum_po_maps WHERE application_id = ? GROUP BY course_id');
        $poCountsStmt->execute([$applicationId]);
        $poCounts = [];
        foreach ($poCountsStmt->fetchAll() as $r) {
            $poCounts[(int) $r['course_id']] = (int) $r['cnt'];
        }

        $deficiencies = [];
        $incomplete4Yr = false;
        foreach ($rows as $row) {
            $code = (string) $row['course_code'];
            $cid = (int) $row['course_id'];
            $hasOverride = trim((string) ($row['regional_rollout_override_note'] ?? '')) !== '' && ((int) $row['year_level']) > 1;

            if ($row['obtl_id'] === null) {
                if (!$hasOverride) {
                    $incomplete4Yr = true;
                }
                continue;
            }

            $isPoMapped = ((int) $row['po_mapped']) === 1 || ($poCounts[$cid] ?? 0) > 0;
            if (!$isPoMapped) {
                $deficiencies[] = ['code' => 'OBTL_UNMAPPED_PO', 'course_code' => $code, 'message' => "$code has unmapped Course Outcomes / PO."];
            }
            if (((int) $row['performance_indicators_aligned']) !== 1) {
                $deficiencies[] = ['code' => 'OBTL_MISSING_PI', 'course_code' => $code, 'message' => "$code lacks aligned Performance Indicators."];
            }
            if (((int) $row['rubrics_attached']) !== 1) {
                $deficiencies[] = ['code' => 'OBTL_MISSING_RUBRICS', 'course_code' => $code, 'message' => "$code is missing assessment rubrics."];
            }
            if (trim((string) $row['prepared_by_name']) === '' || ((int) $row['prepared_by_signed']) !== 1) {
                $deficiencies[] = ['code' => 'OBTL_BLANK_SIGNATURE', 'course_code' => $code, 'message' => "$code has blank Prepared by signature."];
            }
            if (((int) $row['content_matches_title']) !== 1) {
                $deficiencies[] = ['code' => 'OBTL_TITLE_MISMATCH', 'course_code' => $code, 'message' => "$code content does not match course title."];
            }
        }

        if ($incomplete4Yr) {
            $deficiencies[] = ['code' => 'OBTL_4YR_INCOMPLETE', 'course_code' => 'ALL', 'message' => 'Years 1-4 OBTLPs are required at GP unless an explicit regional rollout override is recorded.'];
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function ensureDeliverables(int $applicationId): array
    {
        $ins = $this->pdo->prepare(
            'INSERT IGNORE INTO obe_isa_deliverables (application_id, deliverable_code) VALUES (?, ?)'
        );
        foreach (self::DELIVERABLE_CODES as $code) {
            $ins->execute([$applicationId, $code]);
        }

        $stmt = $this->pdo->prepare(
            'SELECT deliverable_id, application_id, deliverable_code, status, drive_url,
                    content_fingerprint, cqi_calendar_present, linked_assessment_deliverable_id
             FROM obe_isa_deliverables
             WHERE application_id = ?
             ORDER BY deliverable_id ASC'
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @param array<string, mixed> $input
     */
    public function updateDeliverable(int $applicationId, string $deliverableCode, array $input): void
    {
        $code = strtoupper(trim($deliverableCode));
        if (!in_array($code, self::DELIVERABLE_CODES, true)) {
            throw new InvalidArgumentException('Invalid OBE/ISA deliverable code.');
        }
        $this->ensureDeliverables($applicationId);

        $status = strtoupper(trim((string) ($input['status'] ?? 'PENDING')));
        if (!in_array($status, ['PENDING', 'COMPLIED', 'NOT_COMPLIED'], true)) {
            throw new InvalidArgumentException('Invalid deliverable status.');
        }

        $linkedId = isset($input['linked_assessment_deliverable_id']) && $input['linked_assessment_deliverable_id'] !== ''
            ? (int) $input['linked_assessment_deliverable_id']
            : null;

        $stmt = $this->pdo->prepare(
            'UPDATE obe_isa_deliverables
             SET status = ?, drive_url = ?, content_fingerprint = ?, cqi_calendar_present = ?, linked_assessment_deliverable_id = ?
             WHERE application_id = ? AND deliverable_code = ?'
        );
        $stmt->execute([
            $status,
            trim((string) ($input['drive_url'] ?? '')),
            trim((string) ($input['content_fingerprint'] ?? '')),
            !empty($input['cqi_calendar_present']) ? 1 : 0,
            $linkedId,
            $applicationId,
            $code,
        ]);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertIprManual(int $applicationId, array $input): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO ipr_manual_records
             (application_id, bot_resolution_no, president_signed, toc_clean, disclosure_forms_attached, open_source_cc_rules_present, drive_url)
             VALUES (?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                bot_resolution_no = VALUES(bot_resolution_no),
                president_signed = VALUES(president_signed),
                toc_clean = VALUES(toc_clean),
                disclosure_forms_attached = VALUES(disclosure_forms_attached),
                open_source_cc_rules_present = VALUES(open_source_cc_rules_present),
                drive_url = VALUES(drive_url)'
        );
        $stmt->execute([
            $applicationId,
            trim((string) ($input['bot_resolution_no'] ?? '')),
            !empty($input['president_signed']) ? 1 : 0,
            !empty($input['toc_clean']) ? 1 : 0,
            !empty($input['disclosure_forms_attached']) ? 1 : 0,
            !empty($input['open_source_cc_rules_present']) ? 1 : 0,
            trim((string) ($input['drive_url'] ?? '')),
        ]);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getIprManual(int $applicationId): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM ipr_manual_records WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, message: string}>}
     */
    public function evaluateObeIpr(int $applicationId): array
    {
        $delivs = $this->ensureDeliverables($applicationId);
        $deficiencies = [];

        foreach ($delivs as $d) {
            $code = (string) $d['deliverable_code'];
            if ((string) $d['status'] !== 'COMPLIED') {
                $deficiencies[] = ['code' => 'OBE_INCOMPLETE_' . $code, 'message' => "Deliverable $code is not COMPLIED."];
            }
            if (in_array($code, ['PROGRAM_ASSESSMENT_SYSTEM', 'PROGRAM_CQI_MANUAL'], true)) {
                $url = trim((string) $d['drive_url']);
                $fp = trim((string) $d['content_fingerprint']);
                if ($url !== '' || $fp !== '') {
                    $dupStmt = $this->pdo->prepare(
                        'SELECT COUNT(*) FROM obe_isa_deliverables
                         WHERE application_id <> ? AND deliverable_code = ?
                           AND ((drive_url <> "" AND drive_url = ?) OR (content_fingerprint <> "" AND content_fingerprint = ?))'
                    );
                    $dupStmt->execute([$applicationId, $code, $url, $fp]);
                    if ((int) $dupStmt->fetchColumn() > 0) {
                        $deficiencies[] = [
                            'code' => 'OBE_SHARED_DRAFT',
                            'message' => "$code duplicates another program's draft; each program requires its own distinct manual.",
                        ];
                    }
                }
            }
            if ($code === 'PROGRAM_CQI_MANUAL') {
                if (((int) $d['cqi_calendar_present']) !== 1) {
                    $deficiencies[] = ['code' => 'OBE_CQI_CALENDAR', 'message' => 'Program CQI Manual requires an explicit CQI calendar.'];
                }
                if (empty($d['linked_assessment_deliverable_id'])) {
                    $deficiencies[] = ['code' => 'OBE_CQI_LINK', 'message' => 'Program CQI Manual must link to Program Assessment System data sources.'];
                }
            }
        }

        $ipr = $this->getIprManual($applicationId);
        if ($ipr === null
            || trim((string) $ipr['bot_resolution_no']) === ''
            || ((int) $ipr['president_signed']) !== 1
            || ((int) $ipr['toc_clean']) !== 1
            || ((int) $ipr['disclosure_forms_attached']) !== 1
            || ((int) $ipr['open_source_cc_rules_present']) !== 1
        ) {
            $deficiencies[] = [
                'code' => 'IPR_MANUAL_INCOMPLETE',
                'message' => 'IPR Policy & Manual requires BOT Resolution, President signature, clean TOC, disclosure forms, and open-source/CC citation rules.',
            ];
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
        ];
    }
}
