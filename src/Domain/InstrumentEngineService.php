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

        $blk = $this->pdo->prepare(
            'INSERT IGNORE INTO application_statutory_blockers (application_id, blocker_code, blocker_name, rule_summary, status)
             VALUES (?, ?, ?, ?, \'UNVERIFIED\')'
        );
        foreach (self::STATUTORY_BLOCKERS as [$code, $name, $rule]) {
            $blk->execute([$applicationId, $code, $name, $rule]);
        }

        $sup = $this->pdo->prepare(
            'INSERT IGNORE INTO application_supplemental_checks (application_id, parent_section_code, check_code, label, required_stage, status)
             VALUES (?, ?, ?, ?, ?, \'PENDING\')'
        );
        foreach (self::SUPPLEMENTAL_CHECKS as [$parentCode, $chkCode, $label, $stage]) {
            $sup->execute([$applicationId, $parentCode, $chkCode, $label, $stage]);
        }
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
        $this->ensureApplicationInstrument($applicationId);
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

    /**
     * @return list<array<string, mixed>>
     */
    public function listStatutoryBlockers(int $applicationId): array
    {
        $this->ensureApplicationInstrument($applicationId);
        $appStmt = $this->pdo->prepare('SELECT institution_id FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $institutionId = (int) $appStmt->fetchColumn();

        $permitStatus = [];
        $pStmt = $this->pdo->prepare(
            'SELECT permit_type, status, is_provisional, expiry_date FROM statutory_permits WHERE institution_id = ?'
        );
        $pStmt->execute([$institutionId]);
        foreach ($pStmt->fetchAll() as $p) {
            $permitStatus[(string) $p['permit_type']] = $p;
        }

        $permitMap = [
            'SB-01' => 'SEC',
            'SB-02' => 'TCT_OR_LEASE',
            'SB-03' => 'LGU_EDUC_OCCUPANCY',
        ];

        $stmt = $this->pdo->prepare(
            'SELECT blocker_id, blocker_code, blocker_name, rule_summary, status, evidence_ref
             FROM application_statutory_blockers WHERE application_id = ? ORDER BY blocker_code ASC'
        );
        $stmt->execute([$applicationId]);

        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $code = (string) $row['blocker_code'];
            $effective = (string) $row['status'];
            if (isset($permitMap[$code])) {
                $pType = $permitMap[$code];
                $p = $permitStatus[$pType] ?? null;
                if ($p === null || (int) $p['is_provisional'] === 1 || $p['status'] !== 'VERIFIED') {
                    $effective = 'BLOCKED';
                } elseif ($p['expiry_date'] !== null && (string) $p['expiry_date'] < gmdate('Y-m-d')) {
                    $effective = 'BLOCKED';
                } else {
                    $effective = 'CLEARED';
                }
            }
            $row['effective_status'] = $effective;
            $out[] = $row;
        }

        return $out;
    }

    public function updateStatutoryBlocker(
        int $applicationId,
        string $blockerCode,
        string $status,
        ?string $evidenceRef,
        int $actorId
    ): void {
        if (!in_array($status, ['UNVERIFIED', 'CLEARED', 'BLOCKED'], true)) {
            throw new RuntimeException('Invalid statutory blocker status.', 422);
        }
        $cleanRef = $evidenceRef !== null ? trim($evidenceRef) : '';
        if ($cleanRef !== '' && !str_starts_with($cleanRef, 'https://')) {
            throw new RuntimeException('Evidence reference URL must use https://.', 422);
        }
        $this->ensureApplicationInstrument($applicationId);
        $upd = $this->pdo->prepare(
            'UPDATE application_statutory_blockers
             SET status = ?, evidence_ref = ?, updated_by_officer_id = ?
             WHERE application_id = ? AND blocker_code = ?'
        );
        $upd->execute([$status, $cleanRef !== '' ? $cleanRef : null, $actorId, $applicationId, strtoupper(trim($blockerCode))]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSupplementalChecks(int $applicationId): array
    {
        $this->ensureApplicationInstrument($applicationId);
        $stmt = $this->pdo->prepare(
            'SELECT check_id, parent_section_code, check_code, label, required_stage, status, evidence_ref
             FROM application_supplemental_checks WHERE application_id = ? ORDER BY check_id ASC'
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    public function updateSupplementalCheck(
        int $applicationId,
        string $checkCode,
        string $status,
        ?string $evidenceRef,
        int $actorId
    ): void {
        if (!in_array($status, ['PENDING', 'COMPLIED', 'NOT_COMPLIED'], true)) {
            throw new RuntimeException('Invalid supplemental check status.', 422);
        }
        $cleanRef = $evidenceRef !== null ? trim($evidenceRef) : '';
        if ($cleanRef !== '' && !str_starts_with($cleanRef, 'https://')) {
            throw new RuntimeException('Evidence reference URL must use https://.', 422);
        }
        $this->ensureApplicationInstrument($applicationId);
        $upd = $this->pdo->prepare(
            'UPDATE application_supplemental_checks
             SET status = ?, evidence_ref = ?, updated_by_officer_id = ?
             WHERE application_id = ? AND check_code = ?'
        );
        $upd->execute([$status, $cleanRef !== '' ? $cleanRef : null, $actorId, $applicationId, strtoupper(trim($checkCode))]);
    }

    /**
     * @return array{
     *   gate4_eligible: bool,
     *   statutory_blockers: list<array<string, mixed>>,
     *   cmo_deficiencies: list<array<string, mixed>>,
     *   qa_advisories: list<array<string, mixed>>
     * }
     */
    public function evaluateReadiness(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT stage FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $stage = (string) $appStmt->fetchColumn();

        $blockers = [];
        foreach ($this->listStatutoryBlockers($applicationId) as $b) {
            if ($b['effective_status'] !== 'CLEARED') {
                $blockers[] = $b;
            }
        }

        $deficiencies = [];
        $advisories = [];
        foreach ($this->listInstrumentRows($applicationId) as $r) {
            if ($r['effective_status'] !== 'COMPLIED' || $r['effective_severity'] === 'CMO_DEFICIENCY') {
                $deficiencies[] = [
                    'source' => 'INSTRUMENT_ROW',
                    'code' => $r['section_code'],
                    'label' => $r['title'],
                    'status' => $r['effective_status'],
                ];
            } elseif ($r['effective_severity'] === 'QA_ADVISORY') {
                $advisories[] = [
                    'code' => $r['section_code'],
                    'label' => $r['title'],
                    'notes' => $r['evidence_notes'] ?? '',
                ];
            }
        }

        foreach ($this->listSupplementalChecks($applicationId) as $chk) {
            $req = (string) $chk['required_stage'];
            $applies = $req === 'ALL'
                || ($req === 'GP' && $stage === 'GP')
                || ($req === 'GR_OR_RENEWAL' && in_array($stage, ['GR', 'RENEWAL'], true));
            if ($applies && $chk['status'] !== 'COMPLIED') {
                $deficiencies[] = [
                    'source' => 'SUPPLEMENTAL_CHECK',
                    'code' => $chk['check_code'],
                    'label' => $chk['label'],
                    'status' => $chk['status'],
                ];
            }
        }

        return [
            'gate4_eligible' => $blockers === [] && $deficiencies === [],
            'statutory_blockers' => $blockers,
            'cmo_deficiencies' => $deficiencies,
            'qa_advisories' => $advisories,
        ];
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
    public function listStreamlinedExportContext(string $programCode): array
    {
        $prog = strtoupper(trim($programCode));
        $stmt = $this->pdo->prepare(
            "SELECT m.section_id, d.deliverable_id, d.ltr_code, d.item_code, d.doc_code, d.task_type,
                    d.required_artifact, d.requirement_description, d.program_scope, d.stage, d.v4_status,
                    d.for_review_url, d.finalized_url, d.wet_signed_physical,
                    o.full_name AS lead_name
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id AND d.archived_at IS NULL
             LEFT JOIN officers o ON o.officer_id = d.lead_officer_id
             WHERE m.program_code = ?
             ORDER BY m.section_id ASC, d.deliverable_id ASC"
        );
        $stmt->execute([$prog]);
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
