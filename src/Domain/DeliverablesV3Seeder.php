<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class DeliverablesV3Seeder
{
    /**
     * @return array{deliverables: int, mirror_files: int, trackers: int}
     */
    public static function seedFromJson(PDO $pdo, string $jsonPath): array
    {
        $raw = file_get_contents($jsonPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read V3 deliverables fixture: ' . $jsonPath);
        }
        if (str_ends_with($jsonPath, '.gz')) {
            $decoded = gzdecode($raw);
            if ($decoded === false) {
                throw new RuntimeException('Unable to decompress V3 deliverables fixture: ' . $jsonPath);
            }
            $raw = $decoded;
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        // Ensure all 12 LTR PIC officers exist (including DAVID, EFREN for LTR-009)
        $ensureOfficer = $pdo->prepare(
            "INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active)
             VALUES (?, ?, NULL, '[]', 1)
             ON DUPLICATE KEY UPDATE institutional_title = VALUES(institutional_title)"
        );
        $ensureOfficer->execute(['DAVID, EFREN', 'Campus Operations / Facilities Officer']);

        $officerMap = [];
        foreach ($pdo->query('SELECT officer_id, full_name FROM officers')->fetchAll() as $row) {
            $officerMap[strtoupper((string) $row['full_name'])] = (int) $row['officer_id'];
        }
        $fallbackId = reset($officerMap) ?: 1;
        $defaultCycleId = (int) ($pdo->query('SELECT cycle_id FROM compliance_cycles ORDER BY is_default DESC, cycle_id ASC LIMIT 1')->fetchColumn() ?: 1);

        $delivStmt = $pdo->prepare(
            "INSERT INTO v3_deliverables (
                cycle_id, deliverable_key, ltr_code, item_code, eval_area, finding_summary,
                required_artifact, doc_code, eval_citation, program_scope,
                lead_officer_id, joint_role_hint, target_gate_date
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                eval_area = VALUES(eval_area),
                finding_summary = VALUES(finding_summary),
                required_artifact = VALUES(required_artifact),
                doc_code = VALUES(doc_code),
                eval_citation = VALUES(eval_citation),
                program_scope = VALUES(program_scope),
                lead_officer_id = VALUES(lead_officer_id),
                joint_role_hint = VALUES(joint_role_hint),
                target_gate_date = VALUES(target_gate_date)"
        );

        $delivCount = 0;
        foreach ($data['deliverables'] ?? [] as $d) {
            $leadName = strtoupper((string) ($d['lead_officer_name'] ?? ''));
            $leadId = $officerMap[$leadName] ?? $fallbackId;
            $delivStmt->execute([
                $defaultCycleId,
                (string) $d['deliverable_key'],
                (string) $d['ltr_code'],
                (string) $d['item_code'],
                (string) $d['eval_area'],
                (string) $d['finding_summary'],
                (string) $d['required_artifact'],
                (string) $d['doc_code'],
                (string) $d['eval_citation'],
                (string) $d['program_scope'],
                $leadId,
                (string) ($d['joint_role_hint'] ?? ''),
                (string) ($d['target_gate_date'] ?? '2027-01-09'),
            ]);
            $delivCount++;
        }

        $mirrorStmt = $pdo->prepare(
            "INSERT INTO v3_mirror_files (
                relative_path, path_hash, top_folder, file_name, ext, size_bytes,
                folder_layer, hygiene_status, hygiene_reason
             ) VALUES (?, ?, ?, ?, ?, ?, 'LEGACY_MIRROR', ?, ?)
             ON DUPLICATE KEY UPDATE
                size_bytes = VALUES(size_bytes),
                hygiene_status = VALUES(hygiene_status),
                hygiene_reason = VALUES(hygiene_reason)"
        );

        $mirrorCount = 0;
        $pdo->beginTransaction();
        try {
            foreach ($data['mirror_files'] ?? [] as $m) {
                $relPath = (string) $m['relative_path'];
                $mirrorStmt->execute([
                    substr($relPath, 0, 512),
                    hash('sha256', $relPath),
                    substr((string) $m['top_folder'], 0, 128),
                    substr((string) $m['file_name'], 0, 255),
                    substr((string) $m['ext'], 0, 16),
                    (int) $m['size_bytes'],
                    (string) $m['hygiene_status'],
                    substr((string) ($m['hygiene_reason'] ?? ''), 0, 255),
                ]);
                $mirrorCount++;
            }
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        $trackerStmt = $pdo->prepare(
            "INSERT INTO v3_rqat_tracker_baselines (
                program_code, workbook_name, part1_evaluated, part1_total,
                part1_complied, part1_not_complied, part1_mixed, part1_rate, template_anomaly
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                workbook_name = VALUES(workbook_name),
                part1_evaluated = VALUES(part1_evaluated),
                part1_total = VALUES(part1_total),
                part1_complied = VALUES(part1_complied),
                part1_not_complied = VALUES(part1_not_complied),
                part1_mixed = VALUES(part1_mixed),
                part1_rate = VALUES(part1_rate),
                template_anomaly = VALUES(template_anomaly)"
        );

        $trackerCount = 0;
        foreach ($data['rqat_trackers'] ?? [] as $t) {
            $trackerStmt->execute([
                (string) $t['program_code'],
                (string) $t['workbook_name'],
                (int) $t['part1_evaluated'],
                (int) $t['part1_total'],
                (int) $t['part1_complied'],
                (int) $t['part1_not_complied'],
                (int) $t['part1_mixed'],
                (float) $t['part1_rate'],
                (string) ($t['template_anomaly'] ?? ''),
            ]);
            $trackerCount++;
        }

        return [
            'deliverables' => $delivCount,
            'mirror_files' => $mirrorCount,
            'trackers' => $trackerCount,
        ];
    }
}
