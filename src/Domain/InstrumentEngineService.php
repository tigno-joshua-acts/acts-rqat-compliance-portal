<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class InstrumentEngineService
{
    private const DEFAULT_PIC_MAP = [
        'APPLICATION' => 'PIC-11',
        'ESTABLISHMENT' => 'PIC-11',
        'SITE_OWNERSHIP' => 'PIC-09',
        'OCCUPANCY_AND_SAFETY_PERMITS' => 'PIC-09',
        'FEASIBILITY' => 'PIC-11',
        'OTHER_OPERATIONAL_ASPECTS' => 'PIC-09',
        'TUITION_AND_OTHER_FEES' => 'PIC-12',
        'LIBRARY_CMO_22_S2021' => 'PIC-07',
        'GUIDANCE_AND_SAS_CMO_09_S2013' => 'PIC-08',
        'PAYMENT' => 'PIC-12',
        'ADMINISTRATION' => 'PIC-05',
        'FACULTY' => 'PIC-05',
        'QUALIFICATIONS_OF_FACULTY' => 'PIC-05',
        'LOAD' => 'PIC-05',
        'FACULTY_SUPPORT' => 'PIC-11',
        'CURRICULUM' => 'PIC-06',
        'ADDITIONAL_MATH_REQUIREMENT' => 'PIC-02',
        'PRACTICUM_OJT' => 'PIC-10',
        'THESIS_CAPSTONE_AND_OBE_SYLLABI' => 'PIC-02',
        'LABORATORY' => 'PIC-01',
        'COMPLIANCE_OF_HEIS_OBE_ISA' => 'PIC-11',
        'IPR_POLICY' => 'PIC-11',
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function seedCanonicalSections(string $schemaPath): int
    {
        $raw = file_get_contents($schemaPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read CHED instrument schema JSON.');
        }
        $schema = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);

        $existingPics = [];
        foreach ($this->pdo->query('SELECT pic_code FROM pic_deliverable_mappings')->fetchAll(PDO::FETCH_COLUMN) as $p) {
            $existingPics[(string) $p] = true;
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO instrument_sections
                (part_type, section_code, section_order, title, governing_basis, pic_code, shared_across_programs, required_evidence_json, thresholds_json)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                part_type = VALUES(part_type),
                section_order = VALUES(section_order),
                title = VALUES(title),
                governing_basis = VALUES(governing_basis),
                pic_code = VALUES(pic_code),
                shared_across_programs = VALUES(shared_across_programs),
                required_evidence_json = VALUES(required_evidence_json),
                thresholds_json = VALUES(thresholds_json)'
        );

        $count = 0;
        foreach (['PART_I' => 'part_i_sections', 'PART_II' => 'part_ii_sections'] as $partType => $key) {
            $sections = $schema[$key] ?? [];
            if (!is_array($sections)) {
                continue;
            }
            $order = 1;
            foreach ($sections as $sec) {
                if (!is_array($sec) || !isset($sec['id'])) {
                    continue;
                }
                $code = (string) $sec['id'];
                $pic = self::DEFAULT_PIC_MAP[$code] ?? null;
                if ($pic !== null && !isset($existingPics[$pic])) {
                    $pic = null;
                }
                $stmt->execute([
                    $partType,
                    $code,
                    $order++,
                    (string) ($sec['label'] ?? $code),
                    (string) ($sec['basis'] ?? 'CHED MORPHE'),
                    $pic,
                    !empty($sec['shared_across_programs']) ? 1 : 0,
                    json_encode($sec['required_evidence'] ?? [], JSON_THROW_ON_ERROR),
                    json_encode($sec['thresholds'] ?? [], JSON_THROW_ON_ERROR),
                ]);
                $count++;
            }
        }

        return $count;
    }

    public function ensureApplicationInstrument(int $applicationId): void
    {
        $appStmt = $this->pdo->prepare('SELECT application_id FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        if ($appStmt->fetchColumn() === false) {
            throw new RuntimeException('Application not found.', 404);
        }

        $ins = $this->pdo->prepare(
            'INSERT IGNORE INTO application_instrument_rows (application_id, section_id, status, severity)
             SELECT ?, section_id, \'PENDING\', \'NONE\' FROM instrument_sections'
        );
        $ins->execute([$applicationId]);
    }

    public function assignLeadApplication(int $applicationId, ?int $leadApplicationId): void
    {
        if ($leadApplicationId === null) {
            $this->pdo->prepare('UPDATE applications SET lead_application_id = NULL WHERE application_id = ?')
                ->execute([$applicationId]);
            return;
        }
        if ($leadApplicationId === $applicationId) {
            throw new RuntimeException('Application cannot reference itself as Lead.', 422);
        }

        $stmt = $this->pdo->prepare('SELECT application_id, lead_application_id FROM applications WHERE application_id = ?');
        $stmt->execute([$leadApplicationId]);
        $lead = $stmt->fetch();
        if (!is_array($lead)) {
            throw new RuntimeException('Lead application not found.', 404);
        }
        if ($lead['lead_application_id'] !== null) {
            throw new RuntimeException('Part I inheritance supports 1-level Lead to Sibling only.', 422);
        }

        $this->pdo->prepare('UPDATE applications SET lead_application_id = ? WHERE application_id = ?')
            ->execute([$leadApplicationId, $applicationId]);
    }

    public function updateInstrumentRow(
        int $applicationId,
        string $sectionCode,
        string $status,
        ?string $driveUrl,
        string $notes,
        int $actorId,
        bool $overrideInherit = false,
        string $severity = 'NONE'
    ): void {
        if (!in_array($status, ['PENDING', 'COMPLIED', 'NOT_COMPLIED'], true)) {
            throw new RuntimeException('Invalid checklist row status.', 422);
        }
        if (!in_array($severity, ['NONE', 'CMO_DEFICIENCY', 'QA_ADVISORY'], true)) {
            throw new RuntimeException('Invalid checklist severity.', 422);
        }

        $cleanUrl = $driveUrl !== null ? trim($driveUrl) : '';
        if ($cleanUrl !== '' && !str_starts_with($cleanUrl, 'https://')) {
            throw new RuntimeException('Evidence Drive URL must use https://.', 422);
        }

        $secStmt = $this->pdo->prepare('SELECT section_id FROM instrument_sections WHERE section_code = ?');
        $secStmt->execute([strtoupper(trim($sectionCode))]);
        $sectionId = $secStmt->fetchColumn();
        if ($sectionId === false) {
            throw new RuntimeException('Unknown CHED instrument section.', 404);
        }

        $this->ensureApplicationInstrument($applicationId);
        $upd = $this->pdo->prepare(
            'UPDATE application_instrument_rows
             SET status = ?, severity = ?, drive_url = ?, evidence_notes = ?, inherit_override = ?, updated_by_officer_id = ?
             WHERE application_id = ? AND section_id = ?'
        );
        $upd->execute([
            $status,
            $severity,
            $cleanUrl !== '' ? $cleanUrl : null,
            trim($notes) !== '' ? trim($notes) : null,
            $overrideInherit ? 1 : 0,
            $actorId,
            $applicationId,
            (int) $sectionId,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listInstrumentRows(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare(
            'SELECT a.application_id, a.lead_application_id, l.program_code AS lead_program_code
             FROM applications a
             LEFT JOIN applications l ON l.application_id = a.lead_application_id
             WHERE a.application_id = ?'
        );
        $appStmt->execute([$applicationId]);
        $app = $appStmt->fetch();
        if (!is_array($app)) {
            throw new RuntimeException('Application not found.', 404);
        }

        $leadId = $app['lead_application_id'] !== null ? (int) $app['lead_application_id'] : null;
        $leadCode = $app['lead_program_code'] !== null ? (string) $app['lead_program_code'] : null;

        $leadBySection = [];
        if ($leadId !== null) {
            $lStmt = $this->pdo->prepare(
                'SELECT s.section_code, r.status, r.severity, r.drive_url
                 FROM application_instrument_rows r
                 INNER JOIN instrument_sections s ON s.section_id = r.section_id
                 WHERE r.application_id = ?'
            );
            $lStmt->execute([$leadId]);
            foreach ($lStmt->fetchAll() as $lr) {
                $leadBySection[(string) $lr['section_code']] = $lr;
            }
        }

        $stmt = $this->pdo->prepare(
            'SELECT r.row_id, s.section_id, s.part_type, s.section_code, s.section_order, s.title, s.governing_basis,
                    s.pic_code, s.shared_across_programs, r.status, r.severity, r.drive_url, r.evidence_notes, r.inherit_override
             FROM application_instrument_rows r
             INNER JOIN instrument_sections s ON s.section_id = r.section_id
             WHERE r.application_id = ?
             ORDER BY s.part_type ASC, s.section_order ASC'
        );
        $stmt->execute([$applicationId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $secCode = (string) $row['section_code'];
            $isInherited = $leadId !== null
                && $row['part_type'] === 'PART_I'
                && (int) $row['inherit_override'] === 0
                && isset($leadBySection[$secCode]);

            $effectiveStatus = $isInherited ? (string) $leadBySection[$secCode]['status'] : (string) $row['status'];
            $effectiveSeverity = $isInherited ? (string) $leadBySection[$secCode]['severity'] : (string) $row['severity'];
            $row['effective_status'] = $effectiveStatus;
            $row['effective_severity'] = $effectiveSeverity;
            $row['is_inherited'] = $isInherited;
            $row['inheritance_note'] = $isInherited && $leadCode !== null
                ? 'Please refer to ' . $leadCode . ' tool'
                : '';
            $out[] = $row;
        }

        return $out;
    }
}
