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

    private const STATUTORY_BLOCKERS = [
        ['SB-01', 'Lack of Corporate Standing', 'Valid SEC registration with tertiary education stated as primary purpose.'],
        ['SB-02', 'Defective Real Estate Tenure', 'Valid TCT in HEI name or notarized registered Lease Contract >= 5 years.'],
        ['SB-03', 'Absence of Educational Certificate of Occupancy', 'Official LGU Certificate of Occupancy classifying facilities for Educational/Institutional use (no provisional letters).'],
        ['SB-04', 'Omission of Notarized Omnibus Affidavit', 'Notarized Omnibus Affidavit of Completeness, Authenticity, and Correctness signed by President/Chair.'],
        ['SB-05', 'Absence of FT PRC-Licensed Head Librarian', 'Full-time PRC-licensed Head Librarian holding an MLS/MLIS degree.'],
        ['SB-06', 'Unlicensed / Pirated Workstation Software', 'All workstation software must be backed by valid commercial licenses or audited open-source (FOSS) licenses.'],
        ['SB-07', 'Photocopied Textbooks / Copyright Infringement', 'Zero photocopied textbooks on library shelves (RA 8293 Secs. 177/188 & CMO No. 22, s. 2021 Sec. 6.a.1).'],
    ];

    private const SUPPLEMENTAL_CHECKS = [
        ['GUIDANCE_AND_SAS_CMO_09_S2013', 'SAS_RA_10173_DPO', 'RA 10173: Registered Data Protection Officer (DPO) & NPC Certificate', 'ALL'],
        ['GUIDANCE_AND_SAS_CMO_09_S2013', 'SAS_RA_11313_CODI', 'RA 11313: Safe Spaces Act CODI & Grievance Intake Flowchart', 'ALL'],
        ['GUIDANCE_AND_SAS_CMO_09_S2013', 'SAS_RA_11036_MENTAL', 'RA 11036: Institutional Mental Health Policy & Referral Protocol', 'ALL'],
        ['GUIDANCE_AND_SAS_CMO_09_S2013', 'SAS_CLINIC_9PM_MOAS', 'Campus Clinic covering up to 9:00 PM dismissal, Dental MOA & Notarized Hospital Emergency MOA', 'ALL'],
        ['PRACTICUM_OJT', 'OJT_GP_LOIS_IAB', 'CMO 104 s. 2017 (GP): 2-3 OJT Letters of Intent (LOIs) + Industry Advisory Board (IAB) Charter', 'GP'],
        ['PRACTICUM_OJT', 'OJT_GR_MOAS_INSURANCE', 'CMO 104 s. 2017 (GR/Renewal): Active Notarized OJT MOAs + Student Group Accident Insurance', 'GR_OR_RENEWAL'],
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
                $pic = null;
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

    /**
     * Cycle-scoped instrument rows backed directly by instrument_sections + v5_cycle_section_states.
     *
     * @param array<string, mixed> $cycle
     * @return list<array<string, mixed>>
     */
    public function listCycleInstrumentRows(string $programCode, array $cycle): array
    {
        $prog = strtoupper(trim($programCode));
        $cycleId = (int) ($cycle['cycle_id'] ?? 0);
        $part1CycleId = (new CycleService($this->pdo))->part1SourceCycleId($cycle);

        $stmt = $this->pdo->prepare(
            "SELECT s.section_id, s.part_type, s.section_code, s.section_order, s.title, s.governing_basis,
                    s.pic_code, s.shared_across_programs,
                    COALESCE(st.status, 'PENDING') AS status,
                    COALESCE(st.evidence_notes, '') AS evidence_notes
             FROM instrument_sections s
             LEFT JOIN v5_cycle_section_states st
               ON st.section_id = s.section_id
              AND st.program_code = ?
              AND st.cycle_id = CASE WHEN s.part_type = 'PART_I' THEN ? ELSE ? END
             WHERE s.section_code NOT LIKE 'SB-%'
             ORDER BY s.part_type ASC, s.section_order ASC"
        );
        $stmt->execute([$prog, $part1CycleId, $cycleId]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $row['effective_status'] = (string) $row['status'];
            $row['effective_severity'] = 'MINOR';
            $row['drive_url'] = '';
            $row['is_inherited'] = false;
            $row['inheritance_note'] = '';
            $out[] = $row;
        }
        return $out;
    }

    /**
     * Loads active streamlined deliverables & open Steering Committee findings for CHED Instrument export.
     *
     * @return array{
     *   deliverables: list<array<string, mixed>>,
     *   by_section: array<int, list<array<string, mixed>>>,
     *   findings_by_section: array<int, list<array<string, mixed>>>
     * }
     */
    public function listStreamlinedExportContext(string $programCode, ?array $cycle = null): array
    {
        $cycleSvc = new CycleService($this->pdo);
        $activeCycle = $cycle ?? $cycleSvc->getDefaultCycle();
        $cycleId = (int) $activeCycle['cycle_id'];
        $part1HostId = $cycleSvc->part1SourceCycleId($activeCycle);

        $prog = strtoupper(trim($programCode));
        $stmt = $this->pdo->prepare(
            "SELECT m.section_id, d.deliverable_id, d.ltr_code, d.item_code, d.doc_code, d.task_type,
                    d.required_artifact, d.requirement_description, d.program_scope, d.stage, d.v4_status,
                    d.for_review_url, d.finalized_url, d.wet_signed_physical,
                    o.full_name AS lead_name
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id AND d.archived_at IS NULL
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             LEFT JOIN officers o ON o.officer_id = d.lead_officer_id
             WHERE m.program_code = ?
               AND d.cycle_id = CASE WHEN s.part_type = 'PART_I' THEN ? ELSE ? END
             ORDER BY m.section_id ASC, d.deliverable_id ASC"
        );
        $stmt->execute([$prog, $part1HostId, $cycleId]);
        $mapped = $stmt->fetchAll(PDO::FETCH_ASSOC);

        $bySection = [];
        $deliverablesById = [];
        foreach ($mapped as $row) {
            $sid = (int) $row['section_id'];
            $did = (int) $row['deliverable_id'];
            $bySection[$sid][] = $row;
            $deliverablesById[$did] = $row;
        }

        $findingsBySection = [];
        if ($deliverablesById !== []) {
            $ids = array_keys($deliverablesById);
            $in = implode(',', array_fill(0, count($ids), '?'));
            $fStmt = $this->pdo->prepare(
                "SELECT c.deliverable_id, c.tag, c.body
                 FROM v4_deliverable_comments c
                 WHERE c.deliverable_id IN ($in)
                   AND c.tag IN ('Review Insight', 'Blocker / Issue')
                   AND c.resolved_at IS NULL
                 ORDER BY c.created_at DESC, c.comment_id DESC"
            );
            $fStmt->execute($ids);
            $rawFindings = $fStmt->fetchAll(PDO::FETCH_ASSOC);
            $delivToSecs = [];
            foreach ($mapped as $row) {
                $delivToSecs[(int) $row['deliverable_id']][] = (int) $row['section_id'];
            }
            $seenPerSec = [];
            foreach ($rawFindings as $fn) {
                $did = (int) $fn['deliverable_id'];
                foreach ($delivToSecs[$did] ?? [] as $sid) {
                    $dk = $sid . '|' . (string) $fn['tag'] . '|' . strtolower(trim((string) $fn['body']));
                    if (isset($seenPerSec[$dk])) {
                        continue;
                    }
                    $seenPerSec[$dk] = true;
                    $findingsBySection[$sid][] = $fn;
                }
            }
        }

        return [
            'deliverables' => array_values($deliverablesById),
            'by_section' => $bySection,
            'findings_by_section' => $findingsBySection,
        ];
    }
}
