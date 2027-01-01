<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;

/**
 * Idempotent V4 backfill for SB-01..SB-07 sections, v4_status,
 * v4_deliverable_criteria_map, and application_instrument_rows rollups.
 */
final class MigrationService
{
    private const STATUTORY_BLOCKERS = [
        ['SB-01', 11, 'SEC Corporate Registration & Amended Articles (ACTS Colleges, Est. 2008)', 'SEC Certificate + Amended Articles of Incorporation'],
        ['SB-02', 12, 'Transfer Certificate of Title (TCT) or Long-Term Lease Contract', 'Notarized Lease / TCT covering AY 2027-2028'],
        ['SB-03', 13, 'Occupancy Permit, BFP Fire Safety & Sanitary Permits', 'Valid LGU Occupancy, FSIC, and Sanitary Permits'],
        ['SB-04', 14, 'Board of Trustees Resolution & Notarized Application Affidavit', 'Signed BOT Resolution + Notarized Application'],
        ['SB-05', 15, 'Audited Financial Statements & Tuition/Fee Schedule', 'Latest Audited FS + Proposed Fee Schedule'],
        ['SB-06', 16, 'CHED-NCR Initial Permit Filing Fee Official Receipt', 'CHED Cashier Official Receipt'],
        ['SB-07', 17, 'Zero Institutional/External Template Leaks & Finalized PDF Integrity', 'Clean PDFs free of non-ACTS references'],
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, int>
     */
    public function backfill(): array
    {
        $sbCount = $this->ensureStatutoryBlockerSections();
        $rowSeedCount = 0;
        $statusCount = $this->backfillDeliverableStatuses();
        $taskTypeCount = $this->backfillTaskTypes();
        $mappedCount = $this->backfillCriteriaMap();
        $rollupCount = $this->recalculateAllMappedCriteria();
        $insightCount = $this->seedInitialInsights();

        return [
            'sb_sections' => $sbCount,
            'instrument_rows_ensured' => $rowSeedCount,
            'statuses_updated' => $statusCount,
            'task_types_updated' => $taskTypeCount,
            'mapped_links' => $mappedCount,
            'criteria_recalculated' => $rollupCount,
            'insights_seeded' => $insightCount,
            'insights_realigned' => $this->realignInitialInsights(),
            'descriptions_seeded' => $this->seedRequirementDescriptions(),
            'raw_findings_seeded' => $this->seedRawEvaluationFindings(),
            'rqat_remarks_standardized' => $this->standardizeRqatRemarksTag(),
            'roles_deduplicated' => $this->deduplicateOfficerRoles(),
            'drive_links_seeded' => $this->seedDriveLinks(),
            'officer_names_backfilled' => $this->backfillOfficerNamesAndDesignations(),
        ];
    }

    private function ensureStatutoryBlockerSections(): int
    {
        $stmt = $this->pdo->prepare(
            "INSERT INTO instrument_sections
                (part_type, section_code, section_order, title, governing_basis, pic_code, shared_across_programs, required_evidence_json, thresholds_json)
             VALUES ('PART_I', ?, ?, ?, ?, NULL, 1, ?, '{}')
             ON DUPLICATE KEY UPDATE
                part_type = 'PART_I',
                section_order = VALUES(section_order),
                title = VALUES(title),
                governing_basis = VALUES(governing_basis)"
        );
        foreach (self::STATUTORY_BLOCKERS as [$code, $order, $title, $basis]) {
            $stmt->execute([$code, $order, $title, $basis, json_encode([$basis], JSON_THROW_ON_ERROR)]);
        }
        return count(self::STATUTORY_BLOCKERS);
    }

    private function backfillDeliverableStatuses(): int
    {
        $sql = "UPDATE v3_deliverables
                SET v4_status = CASE
                    WHEN stage = 'COMMITTEE_VERIFIED' THEN 'Finalized'
                    WHEN stage IN ('SIGNED', 'GDRIVE') THEN 'For Review'
                    ELSE 'Not Started'
                END
                WHERE v4_status = 'Not Started'
                  AND stage <> 'DRAFT'";
        return $this->pdo->exec($sql) ?: 0;
    }

    private function backfillCriteriaMap(): int
    {
        $sections = [];
        $sharedSections = [];
        foreach ($this->pdo->query('SELECT section_id, section_code, part_type, shared_across_programs FROM instrument_sections')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $code = (string) $row['section_code'];
            $sections[$code] = (int) $row['section_id'];
            if ((string) $row['part_type'] === 'PART_I' || (int) $row['shared_across_programs'] === 1) {
                $sharedSections[$code] = true;
            }
        }
        if ($sections === []) {
            return 0;
        }

        $deliverables = $this->pdo->query(
            'SELECT d.deliverable_id, d.eval_area, d.eval_citation, d.required_artifact, d.finding_summary, d.program_scope
             FROM v3_deliverables d
             LEFT JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
             WHERE m.deliverable_id IS NULL'
        )->fetchAll(PDO::FETCH_ASSOC);

        $ins = $this->pdo->prepare(
            'INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, ?, ?)'
        );

        $inserted = 0;
        foreach ($deliverables as $d) {
            $secCodes = $this->resolveSectionCodes($d, $sections);
            $scopeRaw = strtoupper(trim((string) ($d['program_scope'] ?? '')));
            $scopedProgs = $this->expandPrograms($scopeRaw);
            $isSharedScope = ($scopeRaw === '' || $scopeRaw === 'ALL' || str_contains($scopeRaw, 'INSTITUTIONAL'));
            foreach ($secCodes as $secCode) {
                if (!isset($sections[$secCode])) {
                    continue;
                }
                $secId = $sections[$secCode];
                $targetProgs = ($isSharedScope && isset($sharedSections[$secCode])) ? ['BSCS', 'BSEMC', 'BSIS'] : $scopedProgs;
                foreach ($targetProgs as $prog) {
                    $ins->execute([(int) $d['deliverable_id'], $prog, $secId]);
                    $inserted += $ins->rowCount();
                }
            }
        }
        return $inserted;
    }

    private function recalculateAllMappedCriteria(): int
    {
        $rows = $this->pdo->query(
            'SELECT DISTINCT program_code, section_id FROM v4_deliverable_criteria_map'
        )->fetchAll(PDO::FETCH_ASSOC);

        $cycleSvc = new CycleService($this->pdo);
        $defaultCycle = $cycleSvc->getDefaultCycle();
        $cycleId = (int) $defaultCycle['cycle_id'];
        $part1CycleId = $cycleSvc->part1SourceCycleId($defaultCycle);

        $secPartStmt = $this->pdo->prepare('SELECT part_type FROM instrument_sections WHERE section_id = ?');
        $delivStmt = $this->pdo->prepare(
            'SELECT d.v4_status
             FROM v4_deliverable_criteria_map m
             INNER JOIN v3_deliverables d ON d.deliverable_id = m.deliverable_id
             WHERE m.program_code = ? AND m.section_id = ? AND d.cycle_id = ? AND d.archived_at IS NULL'
        );
        $upsertStmt = $this->pdo->prepare(
            "INSERT INTO v5_cycle_section_states (cycle_id, program_code, section_id, status, is_auto_calculated, row_version)
             VALUES (?, ?, ?, ?, 1, 1)
             ON DUPLICATE KEY UPDATE
                status = IF(is_auto_calculated = 1, VALUES(status), status),
                row_version = row_version + 1"
        );

        $updated = 0;
        foreach ($rows as $pair) {
            $prog = (string) $pair['program_code'];
            $secId = (int) $pair['section_id'];
            $secPartStmt->execute([$secId]);
            $targetCycleId = ((string) $secPartStmt->fetchColumn() === 'PART_I') ? $part1CycleId : $cycleId;
            $delivStmt->execute([$prog, $secId, $targetCycleId]);
            $statuses = $delivStmt->fetchAll(PDO::FETCH_COLUMN);
            if ($statuses === []) {
                continue;
            }
            $allFinal = true;
            $anyActive = false;
            foreach ($statuses as $st) {
                if ($st !== 'Finalized') {
                    $allFinal = false;
                }
                if ($st !== 'Not Started') {
                    $anyActive = true;
                }
            }
            $targetStatus = $allFinal ? 'COMPLIED' : ($anyActive ? 'IN_PROGRESS' : 'PENDING');
            $upsertStmt->execute([$targetCycleId, $prog, $secId, $targetStatus]);
            $updated++;
        }
        return $updated;
    }

    private function backfillTaskTypes(): int
    {
        $sql = "UPDATE v3_deliverables
                SET task_type = 'EXECUTION'
                WHERE task_type = 'DOCUMENT'
                  AND v4_status = 'Not Started'
                  AND (
                    required_artifact LIKE '%Fire Safety Inspection Certificate%'
                    OR required_artifact LIKE '%Sanitary Permit%'
                    OR required_artifact LIKE '%Photo Documentation%'
                    OR required_artifact LIKE '%Photo Exhibits%'
                    OR required_artifact LIKE '%Binding Purchase Orders%'
                    OR eval_area LIKE '%PWD ACCESSIBILITY%'
                    OR eval_area LIKE '%METADATA%SCRUB%'
                  )";
        return $this->pdo->exec($sql) ?: 0;
    }

    private function seedInitialInsights(): int
    {
        if ($this->pdo->query("SHOW TABLES LIKE 'capa_findings'")->fetchColumn() === false
            || $this->pdo->query("SHOW TABLES LIKE 'rqat_evaluations'")->fetchColumn() === false) {
            return 0;
        }
        $existing = (int) $this->pdo->query('SELECT COUNT(*) FROM v4_deliverable_comments')->fetchColumn();
        if ($existing > 0) {
            return 0;
        }
        $findings = $this->pdo->query(
            'SELECT f.finding_code, f.instrument_row_ref, f.rqat_remark, e.ched_reference_no, e.created_by_officer_id
             FROM capa_findings f
             INNER JOIN rqat_evaluations e ON e.evaluation_id = f.evaluation_id
             ORDER BY f.finding_id ASC
             LIMIT 6'
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($findings === []) {
            return 0;
        }

        $delivs = $this->pdo->query('SELECT deliverable_id, doc_code, eval_area, required_artifact FROM v3_deliverables WHERE archived_at IS NULL ORDER BY deliverable_id ASC')->fetchAll(PDO::FETCH_ASSOC);
        if ($delivs === []) {
            return 0;
        }
        $byDocCode = [];
        foreach ($delivs as $d) {
            $byDocCode[(string) $d['doc_code']] = (int) $d['deliverable_id'];
        }

        $ins = $this->pdo->prepare("INSERT INTO v4_deliverable_comments (deliverable_id, officer_id, tag, body) VALUES (?, ?, 'Review Insight', ?)");
        $count = 0;
        foreach ($findings as $idx => $f) {
            $targetDid = $this->resolveChedNcr2026DeliverableId(
                (string) $f['ched_reference_no'] . ' ' . (string) $f['instrument_row_ref'] . ' ' . (string) $f['rqat_remark'],
                $byDocCode
            );
            if ($targetDid === null) {
                $targetDid = (int) $delivs[$idx % count($delivs)]['deliverable_id'];
                $ref = strtoupper((string) $f['instrument_row_ref']);
                foreach ($delivs as $d) {
                    $hay = strtoupper((string) $d['eval_area'] . ' ' . (string) $d['required_artifact']);
                    if ((str_contains($ref, 'IPR') && str_contains($hay, 'IPR'))
                        || (str_contains($ref, 'GPU') && str_contains($hay, 'GPU'))
                        || (str_contains($ref, 'LIBRARY') && str_contains($hay, 'LIBRAR'))
                        || (str_contains($ref, 'OBTL') && str_contains($hay, 'OBTL'))
                        || (str_contains($ref, 'FACULTY') && (str_contains($hay, '201 FILES') || str_contains($hay, '201 PACKET') || str_contains($hay, '201 FILE')))) {
                        $targetDid = (int) $d['deliverable_id'];
                        break;
                    }
                }
            }
            $body = '[' . (string) $f['ched_reference_no'] . ' • Dec 10 RQAT] ' . (string) $f['rqat_remark'];
            $ins->execute([$targetDid, (int) $f['created_by_officer_id'], substr($body, 0, 1000)]);
            $count++;
        }
        return $count;
    }

    /**
     * Realigns any existing [CHED-NCR-2026-*] Review Insights to their exact streamlined doc_code.
     */
    private function realignInitialInsights(): int
    {
        $rows = $this->pdo->query(
            "SELECT comment_id, deliverable_id, body
             FROM v4_deliverable_comments
             WHERE body LIKE '[CHED-NCR-2026-%' AND archived_at IS NULL"
        )->fetchAll(PDO::FETCH_ASSOC);
        if ($rows === []) {
            return 0;
        }
        $byDocCode = [];
        foreach ($this->pdo->query('SELECT deliverable_id, doc_code FROM v3_deliverables WHERE archived_at IS NULL')->fetchAll(PDO::FETCH_ASSOC) as $d) {
            $byDocCode[(string) $d['doc_code']] = (int) $d['deliverable_id'];
        }
        if ($byDocCode === []) {
            return 0;
        }
        $upd = $this->pdo->prepare('UPDATE v4_deliverable_comments SET deliverable_id = ? WHERE comment_id = ?');
        $changed = 0;
        foreach ($rows as $r) {
            $targetDid = $this->resolveChedNcr2026DeliverableId((string) $r['body'], $byDocCode);
            if ($targetDid !== null && $targetDid !== (int) $r['deliverable_id']) {
                $upd->execute([$targetDid, (int) $r['comment_id']]);
                $changed += $upd->rowCount();
            }
        }
        return $changed;
    }

    /**
     * @param array<string, int> $byDocCode
     */
    private function resolveChedNcr2026DeliverableId(string $text, array $byDocCode): ?int
    {
        $u = strtoupper($text);
        if (str_contains($u, 'IPR') || str_contains($u, 'INTELLECTUAL PROPERTY')) {
            return $byDocCode['INST-DOC-049'] ?? null;
        }
        if (str_contains($u, 'GPU') || str_contains($u, 'STUDIO WORKSTATIONS') || str_contains($u, 'ANIMATION')) {
            return $byDocCode['BSEMC-DOC-014'] ?? null;
        }
        if (str_contains($u, 'LIBRAR') || str_contains($u, 'ACCESSION')) {
            return $byDocCode['INST-DOC-029'] ?? ($byDocCode['INST-DOC-026'] ?? null);
        }
        if (str_contains($u, 'OBTL') || str_contains($u, 'II.C CURRICULUM')) {
            return $byDocCode['BSCS-DOC-011'] ?? null;
        }
        if (str_contains($u, 'II.A') || str_contains($u, 'IICT DEAN') || str_contains($u, 'CORE CS FACULTY')) {
            return $byDocCode['INST-DOC-001'] ?? ($byDocCode['BSCS-DOC-003'] ?? null);
        }
        return null;
    }

    /**
     * @param array<string, mixed> $d
     * @param array<string, int> $sections
     * @return list<string>
     */
    private function resolveSectionCodes(array $d, array $sections): array
    {
        $text = strtoupper(
            (string) ($d['eval_area'] ?? '') . ' ' .
            (string) ($d['eval_citation'] ?? '') . ' ' .
            (string) ($d['required_artifact'] ?? '') . ' ' .
            (string) ($d['finding_summary'] ?? '')
        );

        $matched = [];

        // Link any matching Statutory Blocker (SB-01..SB-07) in addition to primary Part I/II area
        $sbRules = [
            'SB-01' => ['SEC ', 'ARTICLES OF INCORPORATION', 'CORPORATE'],
            'SB-02' => ['TCT', 'LEASE', 'SITE OWNERSHIP'],
            'SB-03' => ['OCCUPANCY', 'FSIC', 'FIRE SAFETY', 'SANITARY PERMIT'],
            'SB-04' => ['BOT RESOLUTION', 'OMNIBUS AFFIDAVIT', 'APPLICATION LETTER'],
            'SB-05' => ['AUDITED FINANCIAL', 'TOSF', 'TUITION'],
            'SB-06' => ['FILING FEE', 'SCHOOL BOND', 'OFFICIAL RECEIPT', 'STATUTORY FEE', 'STATUTORY PAYMENTS'],
            'SB-07' => ['TEMPLATE', 'METADATA-SCRUBBED', 'SCRUB'],
        ];
        foreach ($sbRules as $sb => $needles) {
            if (!isset($sections[$sb])) {
                continue;
            }
            if (str_contains($text, $sb)) {
                $matched[] = $sb;
                continue;
            }
            foreach ($needles as $needle) {
                if (str_contains($text, $needle)) {
                    $matched[] = $sb;
                    break;
                }
            }
        }

        // Specific rules ordered before broader ones so LABORATORY, IPR_POLICY, PAYMENT, FACULTY_SUPPORT, FEASIBILITY, FACULTY, OBE_ISA, and ADDITIONAL_MATH_REQUIREMENT match cleanly
        $rules = [
            'OCCUPANCY_AND_SAFETY_PERMITS' => ['OCCUPANCY', 'BFP', 'FIRE SAFETY', 'SANITARY PERMIT', 'RENEWED LGU'],
            'SITE_OWNERSHIP' => ['SITE OWNERSHIP', 'TCT', 'CONTRACT OF LEASE'],
            'FEASIBILITY' => ['FEASIBILITY STUDY', 'MARKET STUDY', 'SHS FEEDER'],
            'APPLICATION' => ['COMPLIANCE COVER LETTER', 'LETTER OF INTENT', 'APPLICATION LETTER'],
            'IPR_POLICY' => ['IPR ', 'IPR MANUAL', 'INTELLECTUAL PROPERTY'],
            'LABORATORY' => ['COMPUTING LABORATORIES', 'GPU LAB', 'WORKSTATION', 'BANDWIDTH', 'LMS', 'LAB MATRIX', 'LABORATORY'],
            'TUITION_AND_OTHER_FEES' => ['TUITION', 'TOSF', 'AUDITED FINANCIAL'],
            'PAYMENT' => ['SCHOOL BOND', 'STATUTORY FEE', 'STATUTORY PAYMENTS', 'FILING FEE', 'LIQUIDATION', 'OFFICIAL RECEIPT'],
            'QUALIFICATIONS_OF_FACULTY' => ['QUALIF', 'MASTER', 'TRANSCRIPT OF RECORDS', 'DIPLOMA', 'PRC', '201 FILE', 'FACULTY COMPOSITION'],
            'FACULTY' => ['FACULTY MATRI', 'FACULTY QUOTA', 'RESEARCH AGENDA'],
            'LOAD' => ['TEACHING LOAD', 'LOAD CAP', 'INDIVIDUAL FACULTY LOADING', 'INDIVIDUAL TEACHING LOAD'],
            'FACULTY_SUPPORT' => ['FACULTY DEVELOPMENT', 'FDP', 'SUPPORT PERSONNEL', 'FACULTY MANUAL', 'CONSULTATION POLICY', 'FACULTY ROOM'],
            'ADDITIONAL_MATH_REQUIREMENT' => ['ADV. MATH', 'ADDITIONAL MATH', 'CALCULUS', 'DISCRETE MATH'],
            'THESIS_CAPSTONE_AND_OBE_SYLLABI' => ['OBTL', 'SYLLAB', 'CAPSTONE', 'THESIS'],
            'PRACTICUM_OJT' => ['OJT', 'PRACTICUM', 'INTERNSHIP', 'IAB'],
            'CURRICULUM' => ['CURRICULUM BALANCING', 'CURRICULUM', 'PROSPECTUS', 'CHECKLIST', 'CMO 25', 'CMO 15'],
            'COMPLIANCE_OF_HEIS_OBE_ISA' => ['OBE ASSESSMENT & CQI', 'OBE', 'ISA', 'CQI'],
            'ESTABLISHMENT' => ['ESTABLISHMENT', 'SEC ', 'ARTICLES OF INCORPORATION', 'CORPORATE', 'BOARD OF TRUSTEES'],
            'LIBRARY_CMO_22_S2021' => ['LIBRARY', 'LIBRARIAN', 'E-RESOURCE', 'BOOK', 'ANTI-PIRACY', 'PERIODICAL'],
            'GUIDANCE_AND_SAS_CMO_09_S2013' => ['GUIDANCE', 'SAS', 'CLINIC', 'DPO', 'SAFE SPACES', 'MENTAL HEALTH', 'HANDBOOK', 'CULTURAL', 'NSTP', 'SNED', 'PWD', 'LOUNGE', 'CANTEEN'],
            'ADMINISTRATION' => ['DEAN', 'PROGRAM HEAD', 'ADMINISTRATION', 'ORGANIZATIONAL'],
            'OTHER_OPERATIONAL_ASPECTS' => ['ENVIRONMENTAL', 'ZONING', 'OPERATIONAL'],
        ];
        foreach ($rules as $code => $needles) {
            if (!isset($sections[$code])) {
                continue;
            }
            foreach ($needles as $needle) {
                if (str_contains($text, $needle)) {
                    $matched[] = $code;
                    break;
                }
            }
        }
        if ($matched === []) {
            $fallback = isset($sections['OTHER_OPERATIONAL_ASPECTS']) ? 'OTHER_OPERATIONAL_ASPECTS' : (array_key_first($sections) ?: null);
            if ($fallback !== null) {
                $matched[] = $fallback;
            }
        }
        return array_values(array_unique($matched));
    }

    /**
     * @return list<string>
     */
    private function expandPrograms(string $scope): array
    {
        $u = strtoupper(trim($scope));
        if ($u === '' || str_contains($u, 'INSTITUTIONAL')) {
            return ['BSCS', 'BSEMC', 'BSIS'];
        }
        $progs = array_values(array_filter(['BSCS', 'BSEMC', 'BSIS'], static fn (string $p): bool => str_contains($u, $p)));
        return $progs !== [] ? $progs : ['BSCS', 'BSEMC', 'BSIS'];
    }

    private function seedRequirementDescriptions(): int
    {
        $byCode = [
            'INST-DOC-001' => 'Must exhibit notarized FT Dean Appointment/Contract, deloading memo (<=9 contact hrs/wk), outside-employment clearance/permit, CV, CTC Diploma/TOR with SO, and ACTS-HR-FM-001 Ranking Worksheet.',
            'INST-DOC-002' => 'Must present a duly notarized Omnibus Affidavit executed by the President/Chairman of the Board of Trustees attesting to the completeness, authenticity, and correctness of all submitted GP application documents (MORPHE Sec. 12).',
            'INST-DOC-003' => 'Must present a signed Letter of Intent addressed to CHED-NCR specifying the exact degree programs, effectivity (AY 2027-2028), and authorized signatory.',
            'INST-DOC-004' => 'Must exhibit SEC-certified Amended Articles of Incorporation and By-Laws explicitly stating tertiary/higher education as a primary corporate purpose.',
            'INST-DOC-005' => 'Must present a notarized Corporate Secretary/President Certification confirming the exact street address, building ownership/lease coverage, and authorized use of the Principal Office and Annex Building.',
            'INST-DOC-006' => 'Must present the official institutional Philosophy, Vision, Mission, Goals, and Objectives (PVMGO) approved by the Board of Trustees.',
            'INST-DOC-007' => 'Must exhibit the latest SEC-received General Information Sheet (GIS) listing current trustees/officers and proof of SEC filing acceptance.',
            'INST-DOC-008' => 'Must exhibit the official SEC Certificate of Filing of Amended Articles of Incorporation reflecting the 2022 corporate name change to Asian Christian Technological School and Colleges, Inc.',
            'INST-DOC-010' => 'Must exhibit a duly notarized and registered Contract of Lease (valid >= 5 years, covering AY 2027-2028 to 2073) explicitly naming ACTS Colleges as lessee and authorizing educational/tertiary school use, or a TCT in the HEI name.',
            'INST-DOC-013' => 'Must exhibit a current, valid City of Taguig Mayor/Business Permit in the name of ACTS Colleges covering the campus address.',
            'INST-DOC-014' => 'Must exhibit an official LGU Office of the Building Official (OBO) Certificate of Occupancy classifying the building(s) for Educational/Institutional occupancy (provisional letters not accepted).',
            'INST-DOC-015' => 'Must present a notarized Corporate Secretary/President Certification confirming the exact street address and authorized tertiary educational use of the Principal Office and Annex Building.',
            'INST-DOC-016' => 'Must exhibit a current, valid BFP Fire Safety Inspection Certificate (FSIC) for the campus and annex buildings (renew expired May 26, 2026 FSIC prior to submission).',
            'INST-DOC-017' => 'Must exhibit a current, valid City Health Office Sanitary Permit for the campus and canteen facilities.',
            'INST-DOC-019' => 'Must exhibit an LGU Zoning/Locational Clearance and site-vicinity certification confirming the campus is free from distractions (cockpits, bars, gambling, markets, funeral parlors) per MORPHE Sec. 17.',
            'INST-DOC-020' => 'Must exhibit a Board of Trustees Resolution or signed schedule approved by the President/BOT detailing tuition per unit and itemized miscellaneous/laboratory fees for AY 2027-2028.',
            'INST-DOC-022' => 'Must exhibit a duly signed and notarized Memorandum of Agreement (MOA) with the South Manila Educational Consortium (SMEC) specifying active library resource-sharing, inter-library access, and validity period.',
            'INST-DOC-023' => 'Must exhibit signed Full-Time Employment Contracts/Appointments, CVs/Bio-Data, and training certificates for all library support personnel (no PRC/Faculty Ranking required).',
            'INST-DOC-026' => 'Must exhibit a notarized Full-Time Librarian Contract/Appointment, valid PRC Librarian License (#6963, exp. 2028), MLIS/BLIS Diploma & TOR, CV, and 2-year supervisory experience proof.',
            'INST-DOC-027' => 'Must present the signed institutional policy/charter creating the Library Advisory Committee (LAC), formal appointment papers of members (Dean, Program Chairs, Librarian), and library fee allocation rule.',
            'INST-DOC-028' => 'Must present an approved Library Manual of Procedures covering face-to-face and online/remote OPAC operations, circulation, cataloging, and disaster preparedness.',
            'INST-DOC-034' => 'Must exhibit a current Mayor/Business Permit and Sanitary Permit for the campus canteen operator or concessionaire.',
            'INST-DOC-035' => 'Must exhibit current LGU Health Certificates / food-handler clearances for all campus canteen personnel.',
            'INST-DOC-036' => 'Must exhibit an Amended Contract of Service explicitly stating fixed term and weekly hours, valid PRC RGC License (#2505, exp. 2029), Diploma/TOR, CV, and 3-year training certificates.',
            'INST-DOC-038' => 'Must exhibit a current, signed and notarized MOA with a PRC-licensed Dentist / AMMT clinic specifying regular on-campus or referral dental service hours covering class schedules.',
            'INST-DOC-039' => 'Must exhibit a signed Nurse Appointment/Contract, valid PRC Nurse License, and duty schedule covering 7:00 AM to 9:00 PM classes.',
            'INST-DOC-040' => 'Must exhibit a signed/notarized Campus Physician Appointment/MOA (with valid PRC license) and an active Emergency Referral MOA with a nearby tertiary hospital.',
            'INST-DOC-041' => 'Must exhibit a duly notarized Security Services Agency MOA, valid PNP-SOSIA License to Operate, and campus guard deployment roster.',
            'INST-DOC-042' => 'Must exhibit the signed Institutional PWD/BP 344 Accessibility Policy, ground-floor classroom assignment protocol, and photo exhibits of ramps/tactile/PWD facilities.',
            'INST-DOC-045' => 'Must exhibit a signed NSTP Coordinator Appointment/Designation paper, CV, and NSTP training credentials.',
            'INST-DOC-047' => 'Must exhibit signed MOAs/MOUs with host barangays or partner agencies for NSTP CWTS/LTS fieldwork, plus photos of the dedicated NSTP office and signage.',
            'INST-DOC-049' => 'Must present a BOT-approved Intellectual Property Rights Policy and Manual containing an explicit Open-Source, Creative Commons, and Fair-Use citation clause for student theses, capstones, and instructional materials.',
            'INST-DOC-055' => 'Must exhibit the official CHED-NCR Cashier Official Receipt for the PHP 8,000 Initial Permit application fee and applicable inspection fee.',
            'INST-DOC-056' => 'Must exhibit the CHEDRO PHP 100,000 School Bond Official Receipt/Surety Bond or written CHED-NCR endorsement confirming exemption for existing HEIs.',
            'BSCS-DOC-001' => 'Must exhibit notarized FT Program Chair Appointment/Contract (or notarized commitment letter for GP), deloading memo (<=12 contact hrs/wk), CV, CTC Diploma/TOR with SO, COEs, and ACTS-HR-FM-001.',
            'BSEMC-DOC-001' => 'Must exhibit BOT Resolution, notarized FT Program Chair Appointment/Contract, deloading memo (<=12 contact hrs/wk), CV, CTC Diploma/TOR with SO, COEs, and ACTS-HR-FM-001.',
            'BSIS-DOC-001' => 'Must exhibit notarized FT Program Chair Appointment/Contract (or notarized commitment letter for GP), deloading memo (<=12 contact hrs/wk), CV, CTC Diploma/TOR with SO, COEs, and ACTS-HR-FM-001.',
            'BSCS-DOC-003' => 'Must exhibit per-faculty ACTS-HR-FM-001 Ranking Worksheet, notarized FT/PT Teaching Contract, CV, CTC Diploma/TOR with SO, Industry/PRC certificates, and COEs.',
            'BSCS-DOC-006' => 'Must exhibit per-faculty ACTS-HR-FM-001 Ranking Worksheet, notarized FT/PT Teaching Contract, CV, CTC Diploma/TOR with SO, Industry/PRC certificates, and COEs.',
            'BSEMC-DOC-002' => 'Must exhibit per-faculty ACTS-HR-FM-001 Ranking Worksheet, notarized FT/PT Teaching Contract, CV, CTC Diploma/TOR with SO, Industry/PRC certificates, and COEs.',
            'BSIS-DOC-002' => 'Must exhibit per-faculty ACTS-HR-FM-001 Ranking Worksheet, notarized FT/PT Teaching Contract, CV, CTC Diploma/TOR with SO, Industry/PRC certificates, and COEs.',
            'BSCS-DOC-007' => 'Must exhibit signed individual faculty load sheets (units, contact hrs, <=4 preps, Dean <=9h, Chair <=12h) and notarized Permits to Teach Outside / Employer Work Clearances for dual-employed/industry faculty.',
            'BSEMC-DOC-007' => 'Must exhibit signed individual faculty load sheets (units, contact hrs, <=4 preps, Dean <=9h, Chair <=12h) and notarized Permits to Teach Outside / Employer Work Clearances for dual-employed/industry faculty.',
            'BSIS-DOC-007' => 'Must exhibit signed individual faculty load sheets (units, contact hrs, <=4 preps, Dean <=9h, Chair <=12h) and notarized Permits to Teach Outside / Employer Work Clearances for dual-employed/industry faculty.',
            'BSEMC-DOC-008' => 'Must exhibit a revised Consultation Hours Memorandum (minimum 4 hrs/week on regular class days), per-faculty schedule matrix, and signed monitoring forms.',
            'BSIS-DOC-008' => 'Must exhibit a revised Consultation Hours Memorandum (minimum 4 hrs/week on regular class days), per-faculty schedule matrix, and signed monitoring forms.',
            'BSCS-DOC-008' => 'Must exhibit the unified ACTS-HR-POL-001 Rev. 03 Faculty Ranking Manual (reconciled Instructor I-Professor III scale with complete approval date), 5-yr Computing FDP with peso budget, and faculty lounge photos.',
            'BSEMC-DOC-010' => 'Must exhibit the unified ACTS-HR-POL-001 Rev. 03 Faculty Ranking Manual (reconciled Instructor I-Professor III scale with complete approval date) and faculty lounge/consultation area photos.',
            'BSIS-DOC-010' => 'Must exhibit the unified ACTS-HR-POL-001 Rev. 03 Faculty Ranking Manual (reconciled Instructor I-Professor III scale with complete approval date) and faculty lounge/consultation area photos.',
            'BSCS-DOC-012' => 'Must exhibit the approved Practicum/OJT Manual, hour-alignment policy (162h BSCS), and sample HTE MOA/deployment guidelines.',
            'BSIS-DOC-013' => 'Must exhibit the approved Practicum/OJT Manual, hour-alignment policy (486h/600h BSIS), and sample HTE MOA/deployment guidelines.',
            'BSCS-DOC-014' => 'Must exhibit the course-to-PO curriculum map, aligned PILO-PO matrix, program performance indicators/assessment tools/targets, and CQI Manual.',
            'BSEMC-DOC-015' => 'Must exhibit the course-to-PO curriculum map, aligned PILO-PO matrix, program performance indicators/assessment tools/targets, and CQI Manual.',
            'BSIS-DOC-015' => 'Must exhibit the course-to-PO curriculum map, aligned PILO-PO matrix, program performance indicators/assessment tools/targets, and CQI Manual.',
            'INST-DOC-009' => 'Must exhibit scaled Annex Building architectural floor plans showing room dimensions, floor areas (sq. m.), classrooms, laboratories, and emergency exits.',
            'INST-DOC-011' => 'Must present a formal Description of the Academic Building detailing total lot/floor area (sq. m.), classroom capacities, ventilation, lighting, and tertiary-exclusive spaces.',
            'INST-DOC-012' => 'Must exhibit scaled Annex Building floor plans aligned with the LGU Certificate of Occupancy and BFP Fire Safety Inspection Certificate.',
            'INST-DOC-018' => 'Must present the Institutional Feasibility Study and Market Viability Addendum citing official PSA/DOLE/DICT labor demand data, 5-year enrollment projections, competing HEIs, and internal SHS feeder evidence.',
            'INST-DOC-021' => 'Must present a signed 3-to-5 Year Library Development Plan with an itemized, BOT/President-approved annual acquisition and modernization budget.',
            'INST-DOC-024' => 'Must exhibit a live, publicly accessible Institutional Library Website with remote Online Public Access Catalog (OPAC) search functionality.',
            'INST-DOC-025' => 'Must exhibit active subscription contracts, official receipts, and login/access proofs for electronic databases (EBSCO/Gale/ProQuest/Wiley/Libib).',
            'INST-DOC-029' => 'Must present a consolidated library holdings matrix (>=3,000/5,000 titles, 10% Filipiniana, >=5 recent titles/course <=5 yrs, >=50 periodicals, >=3 professional journals/program) plus signed anti-piracy disposal manifest.',
            'INST-DOC-030' => 'Must exhibit photos and floor measurements confirming dedicated library seating capacity accommodating at least 5% of total on-site users (CMO No. 22, s. 2021).',
            'INST-DOC-031' => 'Must exhibit dated photographs showing the institutional Vision, Mission, Goals, and Objectives (VMGO) prominently posted inside the library premises.',
            'INST-DOC-032' => 'Must present a documented portfolio of Cultural and Arts programs, student talent activities, and photo/video exhibits.',
            'INST-DOC-033' => 'Must present the official student publication (ACTS Chronicles Vol. 1) and editorial board/adviser documentation.',
            'INST-DOC-037' => 'Must present a signed inventory of standardized psychological tests, counseling intake forms, and assessment tools maintained by the Guidance Office.',
            'INST-DOC-043' => 'Must present the Sports Development Program documentation, intramural/athletic schedules, and photo exhibits of courts and sports facilities.',
            'INST-DOC-044' => 'Must present CHED-aligned, approved modular syllabi for NSTP 1 and NSTP 2 (CWTS/LTS) with 6-unit credit allocation.',
            'INST-DOC-046' => 'Must exhibit authenticated/CTC Diploma and Transcript of Records (TOR) for the designated NSTP Coordinator (Vincent Buenavidez).',
            'INST-DOC-048' => 'Must exhibit labeled photo portfolio of physical facilities used exclusively for tertiary programs (school site, classrooms, lecture rooms, and laboratories).',
            'INST-DOC-050' => 'Must exhibit labeled photo documentation and seating/capacity details of the dedicated Student Lounge & collaborative study area.',
            'INST-DOC-051' => 'Must exhibit labeled photo documentation of the Faculty Lounge with dedicated space for student academic consultation and faculty workstations.',
            'INST-DOC-052' => 'Must exhibit labeled photo documentation (and notarized MOA if outsourced) of Campus Sports and Recreational facilities.',
            'INST-DOC-053' => 'Must exhibit labeled photo documentation of the Campus Canteen and dining area showing clean, adequate student seating.',
            'INST-DOC-054' => 'Must exhibit labeled photo documentation and equipment inventory of the Audio-Visual Room (AVR).',
            'INST-TSK-001' => 'Action Task: Conduct campus safety & security walkthrough and capture dated photo exhibits of fire exit signage, PWD ramps, CCTV, and guard post.',
            'BSCS-DOC-002' => 'Must present a program-specific BSCS Faculty Composition & Qualification Matrix proving >=3 FT faculty, >=40% core/prof units by FT, >=60% CS degree holders, and >=30% FT with graduate CS degrees.',
            'BSCS-DOC-004' => 'Must present a BSCS-aligned 5-Year Faculty Research Agenda and list of ongoing, completed, presented, and published faculty research (last 5 years) with abstracts/acceptance letters.',
            'BSCS-DOC-005' => 'Must present a membership matrix and photocopies of active certificates in computing professional organizations (PSITE, PCS, ACM, IEEE) showing role and duration.',
            'BSCS-DOC-009' => 'Must present the revised BSCS Curriculum & Prerequisite Flowchart incorporating the required 3-unit Pure Mathematics course (Calculus / Linear Algebra) and syllabus.',
            'BSCS-DOC-010' => 'Must present the BOT-approved Comparative Curriculum Matrix (CHED CMO 25 vs. ACTS), unit breakdown by cluster, program prospectus, and prerequisite flowchart.',
            'BSCS-DOC-011' => 'Must present signed, OBE-compliant syllabi (OBTLPs) for all 4 years of BSCS (including fixed CS112 Week 18/19), CO-PO mappings, grading rubrics, and Capstone Project framework.',
            'BSCS-DOC-013' => 'Must present signed Computing Lab hardware/software inventory (1:1 lab ratio, >=1/5 student terminals, >=4 Mbps/500 students), software licenses/FOSS audit, 5-yr Lab Dev Plan, and WiFi/LMS proof.',
            'BSCS-DOC-015' => 'Must exhibit the official CHED-NCR Cashier Official Receipt for the PHP 15,000 BSCS Initial Permit inspection fee.',
            'BSEMC-DOC-003' => 'Must present a program-specific BSEMC Faculty Composition & Qualification Matrix proving >=3 FT faculty, >=40% core/prof units by FT, and relevant EMC/industry portfolios (last 2 yrs).',
            'BSEMC-DOC-004' => 'Must present a BSEMC-aligned 5-Year Faculty Research Agenda (Digital Animation / Game Dev) and list of ongoing/completed/published faculty research with abstracts.',
            'BSEMC-DOC-005' => 'Must present a membership matrix and photocopies of active certificates in computing/EMC professional organizations (PSITE, PCS, ACM, IEEE, GDAP) showing role and duration.',
            'BSEMC-DOC-006' => 'Must present the BSEMC GE, PE (Rolly Tagalog) & Specialist Faculty Qualification Matrix showing Master\'s degree alignment and bundled Teaching 201 Packets (ACTS-HR-FM-001).',
            'BSEMC-DOC-009' => 'Must present a computing/EMC-specific 5-Year Faculty Development Plan with approved peso budget (scholarships, industry certs) and off-campus training certificates (last 2 years).',
            'BSEMC-DOC-011' => 'Must present the BOT-approved Comparative Curriculum Matrix (CMO 2/25 vs. ACTS) including missing prescribed EMC courses, 9 GE electives, Peace/IP integration, PATHFIT, and 9 classified EMC electives.',
            'BSEMC-DOC-012' => 'Must present signed, OBE-compliant syllabi (OBTLPs) for all 4 years of BSEMC, CO-PO mappings, assessment rubrics, and justified Capstone Project framework.',
            'BSEMC-DOC-013' => 'Must present approved BSEMC Practicum/OJT Guidelines reflecting 9 units / 460 hours and 80% prerequisite unit completion rule.',
            'BSEMC-DOC-014' => 'Must present signed GPU/EMC Lab hardware/software inventory (32GB RAM / 8GB VRAM specs), binding purchase orders, commercial/FOSS software licenses, 5-yr Lab Dev Plan, and WiFi/LMS proof.',
            'BSEMC-DOC-016' => 'Must exhibit the official CHED-NCR Cashier Official Receipt for the PHP 15,000 BSEMC Initial Permit inspection fee.',
            'BSIS-DOC-003' => 'Must present a program-specific BSIS Faculty Composition & Qualification Matrix proving >=3 FT faculty (including Suarez), >=40% core/prof units by FT, and IS/business-domain alignment.',
            'BSIS-DOC-004' => 'Must present a BSIS-aligned 5-Year Faculty Research Agenda and list of ongoing, completed, presented, and published faculty research (last 5 years) with abstracts/acceptance letters.',
            'BSIS-DOC-005' => 'Must present a membership matrix and photocopies of active certificates in computing/IS professional organizations (PSITE, PCS, ACM, IEEE) showing role and duration.',
            'BSIS-DOC-006' => 'Must present the BSIS GE, PE (Rolly Tagalog) & Program Faculty Qualification Matrix showing Master\'s degree holders teaching in specialization and bundled Teaching 201 Packets.',
            'BSIS-DOC-009' => 'Must present a computing/IS-specific 5-Year Faculty Development Plan with approved peso budget (scholarships, industry certs) and off-campus training certificates (last 2 years).',
            'BSIS-DOC-011' => 'Must present the BOT-approved Comparative Curriculum Matrix (CMO 25 vs. ACTS), unit breakdown by cluster, program prospectus, and prerequisite flowchart.',
            'BSIS-DOC-012' => 'Must present signed, OBE-compliant syllabi (OBTLPs) for all 4 years of BSIS (including rewritten IS 223 Business Process Management), CO-PO mappings, and grading rubrics.',
            'BSIS-DOC-014' => 'Must present signed Computing Lab hardware/software inventory (1:1 lab ratio, >=1/5 student terminals, >=4 Mbps/500 students), software licenses/FOSS audit, 5-yr Lab Dev Plan, and WiFi/LMS proof.',
            'BSIS-DOC-016' => 'Must exhibit the official CHED-NCR Cashier Official Receipt for the PHP 15,000 BSIS Initial Permit inspection fee.',
        ];

        $upd = $this->pdo->prepare('UPDATE v3_deliverables SET requirement_description = ? WHERE doc_code = ? AND (requirement_description IS NULL OR TRIM(requirement_description) = \'\')');
        $cnt = 0;
        foreach ($byCode as $code => $desc) {
            $upd->execute([$desc, $code]);
            $cnt += $upd->rowCount();
        }

        // Catch-all for any remaining active deliverables without a description
        $rem = $this->pdo->query(
            "SELECT deliverable_id, required_artifact
             FROM v3_deliverables
             WHERE archived_at IS NULL
               AND (requirement_description IS NULL OR TRIM(requirement_description) = '')"
        )->fetchAll(PDO::FETCH_ASSOC);
        $updId = $this->pdo->prepare('UPDATE v3_deliverables SET requirement_description = ? WHERE deliverable_id = ?');
        foreach ($rem as $row) {
            $title = (string) $row['required_artifact'];
            $updId->execute([
                "Must present verified, signed, and CHED-compliant documentation for: {$title} (covering AY 2027-2028 GP submission).",
                (int) $row['deliverable_id'],
            ]);
            $cnt++;
        }

        return $cnt;
    }

    /**
     * Ensures all findings across Raw Evaluations Tools (BSCS, BSEMC, BSIS)
     * are accurately seeded into finding_summary and Pinned Steering Committee Findings.
     */
    private function seedRawEvaluationFindings(): int
    {
        $findingsByCode = [
            'INST-DOC-001' => '[Not Complied] Obs: Dean Mr. Roclyn B. Yamson holds BSIT, MIT and is enrolled in DIT at AMA Univ. (SY 2025-2026), but CV lists DIT and FT post at an external LGU university (2024-2025). Rec: Submit notarized appointment as Dean, present original MIT diploma and TOR with Special Order to clarify name spelling, and reconcile CV.',
            'INST-DOC-018' => '[Not Complied] Obs: Feasibility Study market viability section lacks source of data for employment opportunities and supporting evidence on internal feeder system. Rec: Indicate source of data for employment opportunities and provide evidence on internal feeder system.',
            'INST-DOC-019' => '[Complied] Obs: School location checked against non-conducive establishments (cockpits, bars, funeral parlors, jails, cemeteries, etc.).',
            'INST-DOC-056' => '[Complied / N/A] Obs: School bond in the amount of PHP 100,000.00 (With Bond from previous application).',
            'BSCS-DOC-001' => '[Not Complied] Obs: Ms. Joane Pearl G. Carandang confirmed as BSCS Program Head, but no COE or notarized appointment/commitment letter submitted; CV lists 3 concurrent posts (Pateros Tech College, external LGU university, DXC Tech) and 18 units across BSCS/BSEMC/BSIS. Rec: Submit notarized FT appointment/commitment letter, COEs from prior institutions, and proof of separation/non-FT post upon assumption.',
            'BSCS-DOC-003' => '[Not Complied] Obs: Same 5 faculty presented across BSCS/BSEMC/BSIS with no dedicated BSCS faculty, no notarized FT appointments/FT compensation for >=3 BSCS faculty, no COEs for industry practitioners (De La Cruz, Tigno, Carandang), and no course-by-course 40% FT unit breakdown. Rec: Submit notarized FT appointments with FT compensation for >=3 BSCS faculty, certificates of no outside FT employment, COEs (or classify practitioners as PT), and course-by-course FT share computation.',
            'BSCS-DOC-006' => '[Not Complied] Obs: Ms. Carandang & Mr. De La Cruz (BSCS) and Mr. Yamson (BSIT) hold MIT; Mr. Tigno & Mr. Baptista (BSCE) qualify via MIT (but 30% MSCS rule unmet). No GE teaching assignment submitted for BSCS (summary covers BSTM/BSOA/BSNED only); several GE faculty lack completed Master\'s degrees; honoraria paid hourly even to FT faculty; PE instructor Mr. Rolly Tagalog (MAEd PE) is qualified. Rec: Submit BSCS GE faculty matrix with Master\'s degree holders in specialization and include Mr. Tagalog in BSCS PE loading.',
            'BSCS-DOC-007' => '[Not Complied] Obs: Computing faculty carry 18 units across 3 programs with unverified concurrent outside posts (De La Cruz, Tigno, Carandang, Yamson), no signed individual teaching loads, preparations count, or outside teaching permits. Dean Yamson (18u > 9h cap) and BSCS Chair Carandang (18u > 12h cap) exceed load caps. Consultation Hours Memo (June 15, 2025) is internally inconsistent ("not less than 4h weekly" vs "30m to 4h") with no per-faculty consultation schedule. Rec: Reduce Dean <=9h and Chair <=12h, submit signed loads/preps/outside permits, revise consultation memo (>=4h/wk on class days), and submit faculty consultation schedules.',
            'BSCS-DOC-008' => '[Not Complied] Obs: FDP with GAD Policies (SY 2025-2030) prepared for Institute of Education (early childhood education) with no computing activities or peso budget; no list of off-campus computing activities. Faculty Manual has two inconsistent ranking scales (Instructor I-Prof III vs I-A to I-H) and incomplete approval date (missing year on October 11 signature line). Faculty room has long table/chairs only with no dedicated student consultation area. Rec: Submit computing FDP with budget, off-campus certificates (last 2 yrs), reconciled ranking manual with complete approval date, and improved faculty lounge/consultation area.',
            'BSCS-DOC-010' => '[Not Complied] Obs: Two versions submitted with inconsistent signatories (Gagtan vs Pacleb) and unit totals (142u vs 150u summary). Missing 9 GE Electives, Social Issues & Professional Practice (3u), Peace Studies & IP Studies syllabi/integration, NSTP component (CWTS/LTS/ROTC), prerequisites, and PATHFIT 1 unit fix (3->2u) + PATHFIT 3-4 activities. Rec: Revise BSCS curriculum per CMO 25, separate 16u STP, and secure BOT approval.',
            'BSCS-DOC-011' => '[Not Complied] Obs: OBTLPs submitted for 1st and 2nd year only (~25 courses); none for 3rd/4th year, electives, practicum, or thesis. Sample CS112 OBTLP has unmapped CO-POs, misaligned performance indicators, misaligned methodology/assessment columns, duplicate Final Exam in Weeks 18 & 19, no rubrics, and blank unsigned "Prepared by". Rec: Complete signed OBTLPs for all 4 years, map COs to POs, align indicators/assessments, and attach rubrics.',
            'BSCS-DOC-014' => '[Not Complied] Obs: Original curriculum maps 8 PILOs to 8 POs (nearly all mapped only to PO1); compliance omits matrix; no BSCS-specific PEOs, course-to-PO curriculum map, or program-level performance indicators/measurement system. Shared Assessment & Evaluation System lists sample outcomes rather than BSCS POs, has no rubrics, and is unsigned. Generic unsigned CQI System lacks assessment links and BSCS CQI calendar/committee. Rec: State BSCS POs, fix PILO-PO & course-to-PO maps, define indicators/tools/targets, and approve BSCS-aligned Assessment & CQI systems with CQI calendar.',
            'BSCS-DOC-015' => '[Not Complied] Obs: CHED-NCR Inspection Fee (PHP 15,000.00; Non-PSG PHP 30,000.00 per CAO 4, s. 2012) Official Receipt pending. Rec: Settle application and inspection fees on or before December 17, 2026.',
            'BSEMC-DOC-001' => '[Not Complied] Obs: Mr. Roclyn Yamson listed as Program Chair (BSIT, MSIT, ongoing DIT); no dedicated BS EMC Program Chair identified. Rec: Identify a dedicated program chair for BS EMC.',
            'BSEMC-DOC-002' => '[Not Complied] Obs: No proof of industry experience within the last two (2) years related to BS EMC; faculty teaching loads submitted across BSCS/BSIS/BSEMC without EMC course alignment. Rec: Ensure FT/PT faculty have relevant BSEMC industry experience within the last 2 years and submit supporting alignment documents.',
            'BSEMC-DOC-006' => '[Not Complied] Obs: None of the 5 faculty members has an explicitly identified degree or international certification in Entertainment and Multimedia Computing, Game Development, Digital Animation, or Multimedia Production (Tigno: Appian/PEGA; Bautista: AI Ready ASEAN/Microsoft); duration and recency of relevant IT experience not documented. Several GE faculty lack completed Master\'s degrees (Bunghalan, Caindoy, Grijalde ongoing MAEd; Bardaje, Alambra, Fernandez, K. Lavado ongoing MBA; Mago degree unstated). Mr. Rolly Tagalog (MAEd PE) is qualified. Rec: Document EMC specialization alignment/certifications and experience recency, submit GE faculty matrix of Master\'s holders, and include Mr. Tagalog in BSEMC PE loading.',
            'BSEMC-DOC-010' => '[Not Complied] Obs: No list of off-campus computing professional activities submitted; Faculty Room has long table/chairs only without dedicated student-faculty consultation room. Rec: Submit off-campus activity certificates (last 2 years) and proof of improved faculty lounge with dedicated consultation area and computers.',
            'BSEMC-DOC-011' => '[Not Complied] Obs: GE is 27u (9 GE Electives missing); Prof/ICT/Capstone 84u vs 96u; OJT 6u (3u lacking); Total 159u (incl. 16u STP). Absence of defined EMC specialization (DAT/GD); missing 5 prescribed CMO 2/14 courses (Freehand & Digital Drawing, Principles of 3D Animation, Scriptwriting & Storyboard Design, Principles of Animation, Design Production Process); 9 EMC electives unclassified; PE 1-4 not updated to PATHFIT; no Peace/IP Studies. Rec: Revise BSEMC curriculum per CMO 2/14 & CMO 39/21 and secure BOT approval.',
            'BSEMC-DOC-012' => '[Not Complied] Obs: Capstone Project allocated 9 units (exceeds the required 6 units); 4-year OBE syllabi/rubrics incomplete. Rec: Review and justify the 9-unit Capstone Project allocation and complete signed 4-year OBTLPs.',
            'BSEMC-DOC-014' => '[Not Complied] Obs: Hardware/software inventory, software licenses (proprietary/FOSS), course-specific lab equipment (including routers/switches), and building-wide WiFi hotspot expansion plan incomplete. Rec: Submit courses with laboratory components and needed hardware/software, current lab hardware & software inventory with licenses, and plan to expand WiFi hotspot across all floors.',
            'BSEMC-DOC-015' => '[Not Complied] Obs: BSEMC OBE & ISA compliance package incomplete (Program Outcomes, Curriculum Map & unit justification, Performance Indicators & measurement system, OBE Syllabi, Program Assessment & Evaluation system, and CQI system). Rec: Submit complete, approved BSEMC OBE/ISA documentation aligned with CMO 2/14 & CMO 25.',
            'BSEMC-DOC-016' => '[Not Complied] Obs: CHED-NCR Inspection Fee (PHP 15,000.00) Official Receipt pending (please refer to BSCS tool). Rec: Settle application and inspection fees on or before December 17, 2026.',
            'BSIS-DOC-001' => '[Not Complied] Obs: Mr. Angelo Y. Suarez designated as BSIS Program Head, but MIT listed as "Graduating, July 2026" with no diploma/TOR conferred in Dec 10 submission, no BSCpE diploma, no COE, no notarized FT appointment/commitment letter, and resume lists current FT Instructor at an external LGU university (Sept 2021-present). Rec: Submit MIT & BSCpE diplomas/TOR with SO, COEs, notarized FT appointment/commitment letter, and proof of separation/non-FT post from prior institution.',
            'BSIS-DOC-002' => '[Not Complied] Obs: Same 5 faculty listed across BSCS/BSEMC/BSIS with no dedicated BSIS faculty, no appointment contracts, Mr. Suarez omitted from matrix, no course-by-course 40% FT unit breakdown (only 1st-year courses shown), and no COEs for industry practitioners (De La Cruz, Tigno, Carandang). Rec: Submit notarized FT appointments with FT compensation for >=3 BSIS faculty, certificates of no outside FT employment, COEs (or classify practitioners as PT), course-by-course 40% FT share for first 2 years, and include Mr. Suarez.',
            'BSIS-DOC-006' => '[Not Complied] Obs: Ms. Carandang & Mr. De La Cruz (BSCS) and Mr. Yamson (BSIT) hold MIT; Mr. Tigno & Mr. Baptista (BSCE) qualify via MIT. No GE teaching assignment submitted for BSIS (summary covers BSTM/BSOA/BSNED only); several GE faculty lack completed Master\'s degrees; PE instructor Mr. Rolly Tagalog (MAEd PE) is qualified. Rec: Submit BSIS GE faculty matrix with Master\'s degree holders teaching in specialization and include Mr. Tagalog in BSIS PE loading.',
            'BSIS-DOC-007' => '[Not Complied] Obs: Computing faculty carry 18 units across 3 programs with unverified concurrent outside posts (De La Cruz, Tigno, Carandang, Yamson), no signed individual teaching loads, preparations count, or outside teaching permits. Dean Yamson (18u > 9h cap) exceeds load cap, and no teaching load was submitted for BSIS Chair Mr. Suarez (<=12h cap unverified). Rec: Reduce Dean <=9h, submit signed teaching load of Mr. Suarez (<=12h), and submit signed loads showing units, contact hours, preps, and outside permits.',
            'BSIS-DOC-009' => '[Not Complied] Obs: FDP with GAD Policies (SY 2025-2030) prepared for Institute of Education (early childhood education) with no computing activities or peso budget; no list of off-campus computing activities presented. Rec: Submit computing FDP with specific activities (graduate scholarships, industry certifications) and approved budget, plus list of off-campus activities with certificates for last 2 years.',
            'BSIS-DOC-010' => '[Not Complied] Obs: Section IV of Faculty Manual (2024) provides Instructor I-Professor III ranking but also has a separate I-A to I-H step scale and missing approval year on October 11 signature line. Faculty room/consultation area lacks proof of dedicated student consultation facilities. Rec: Reconcile the two ranking scales, complete the approval date, and submit proof of improved faculty lounge with student consultation area.',
            'BSIS-DOC-011' => '[Not Complied] Obs: Two curriculum versions submitted with inconsistent signatories (Gagtan vs Pacleb) and unit totals (138u vs 141u summary; claims 36 GEu vs 24u in plan); compliance omits PILO-PO matrix; no prerequisites. Missing Life & Works of Rizal (3u), 9 GE Electives, NSTP component (CWTS/LTS/ROTC), PATHFIT 1-4 titles/activities, Peace & IP Studies, and 6 CMO 25 BSIS courses (Fundamentals of IS, Professional Issues in IS, IT Infrastructure & Network Tech, Org & Mgmt Concepts, Financial Mgmt, Eval of Business Performance); only 6 of 12 IS elective units; Info Mgmt description misaligned; IT Project Mgmt should be IS Project Mgmt. Rec: Revise BSIS curriculum per CMO 25, separate 16u STP, clarify file authorship, and secure BOT approval.',
            'BSIS-DOC-014' => '[Not Complied] Obs: Hardware/software inventory, software licenses (proprietary/FOSS), course-specific lab equipment (including routers/switches), and building-wide WiFi hotspot expansion plan incomplete. Rec: Submit courses with laboratory components and needed hardware/software, current lab hardware & software inventory with licenses, and plan to expand WiFi hotspot across all floors.',
            'BSIS-DOC-015' => '[Not Complied] Obs: Original lists 8 PILOs and 9 POs (misaligned: PILO 5-8 mapped only to PO1); compliance omits matrix; no course-to-PO curriculum map or program-level performance indicators/measurement system (and IS 223 BPM OBTLP has Web Systems content). Shared Assessment & Evaluation System lists sample outcomes rather than BSIS POs, has no rubrics, does not identify where each outcome is assessed, and is unsigned. Rec: State BSIS POs per CMO 25, fix PILO-PO & course-to-PO maps, define indicators/tools/targets, and approve BSIS-aligned Assessment & Evaluation system.',
            'BSIS-DOC-016' => '[Not Complied] Obs: CHED-NCR Inspection Fee (PHP 15,000.00) Official Receipt pending (please refer to BSCS tool). Rec: Settle application and inspection fees on or before December 17, 2026.',
        ];

        $sel = $this->pdo->prepare('SELECT deliverable_id FROM v3_deliverables WHERE doc_code = ? AND archived_at IS NULL LIMIT 1');
        $upd = $this->pdo->prepare('UPDATE v3_deliverables SET finding_summary = ? WHERE deliverable_id = ?');
        $chkCmt = $this->pdo->prepare("SELECT COUNT(*) FROM v4_deliverable_comments WHERE deliverable_id = ? AND tag IN ('Review Insight', 'Blocker / Issue')");
        $updCmt = $this->pdo->prepare("UPDATE v4_deliverable_comments SET body = ? WHERE deliverable_id = ? AND tag = 'Review Insight' AND (body LIKE '[CHED-NCR %' OR body LIKE '[Not Complied] Obs:%') ORDER BY comment_id ASC LIMIT 1");
        $insCmt = $this->pdo->prepare("INSERT INTO v4_deliverable_comments (deliverable_id, officer_id, tag, body) VALUES (?, ?, 'Review Insight', ?)");
        $actorId = (int) ($this->pdo->query('SELECT officer_id FROM officers WHERE is_active = 1 ORDER BY officer_id ASC LIMIT 1')->fetchColumn() ?: 1);
        $refreshCommentsFor = [
            'BSCS-DOC-003', 'BSCS-DOC-006', 'BSCS-DOC-007', 'BSCS-DOC-008', 'BSCS-DOC-010', 'BSCS-DOC-011', 'BSCS-DOC-014',
            'BSEMC-DOC-001', 'BSEMC-DOC-002', 'BSEMC-DOC-006', 'BSEMC-DOC-014',
            'BSIS-DOC-002', 'BSIS-DOC-006', 'BSIS-DOC-007', 'BSIS-DOC-009', 'BSIS-DOC-010', 'BSIS-DOC-011', 'BSIS-DOC-014', 'BSIS-DOC-015', 'BSIS-DOC-016',
        ];

        $updated = 0;
        foreach ($findingsByCode as $code => $summary) {
            $sel->execute([$code]);
            $did = (int) ($sel->fetchColumn() ?: 0);
            if ($did <= 0) {
                continue;
            }
            $upd->execute([$summary, $did]);
            $updated++;
            if (str_starts_with($summary, '[Not Complied]')) {
                $chkCmt->execute([$did]);
                $cnt = (int) $chkCmt->fetchColumn();
                if ($cnt === 0) {
                    $insCmt->execute([$did, $actorId, $summary]);
                } elseif (in_array($code, $refreshCommentsFor, true)) {
                    $updCmt->execute([$summary, $did]);
                }
            }
        }
        return $updated;
    }

    /**
     * Populates for_review_url and finalized_url from the canonical Drive folder fixture
     * only when blank, preserving any user-edited links.
     */
    private function seedDriveLinks(): int
    {
        $fixture = dirname(__DIR__, 2) . '/scripts/fixtures/gdrive_links_seed.json';
        if (!is_file($fixture)) {
            return 0;
        }
        $decoded = json_decode((string) file_get_contents($fixture), true);
        if (!is_array($decoded)) {
            return 0;
        }

        $upd = $this->pdo->prepare(
            "UPDATE v3_deliverables
             SET for_review_url = CASE WHEN for_review_url IS NULL OR TRIM(for_review_url) = '' THEN ? ELSE for_review_url END,
                 finalized_url = CASE WHEN finalized_url IS NULL OR TRIM(finalized_url) = '' THEN ? ELSE finalized_url END
             WHERE doc_code = ? AND archived_at IS NULL
               AND ((for_review_url IS NULL OR TRIM(for_review_url) = '') OR (finalized_url IS NULL OR TRIM(finalized_url) = ''))"
        );
        $cnt = 0;
        foreach ($decoded as $code => $urls) {
            if (!is_array($urls) || count($urls) < 2) {
                continue;
            }
            $upd->execute([(string) $urls[0], (string) $urls[1], (string) $code]);
            $cnt += $upd->rowCount();
        }
        return $cnt;
    }

    /**
     * Upserts the 104 streamlined deliverables and their exact Part -> Area -> Criteria mappings,
     * and removes legacy ACTS-2026-LTR-* rows not in the streamlined baseline.
     *
     * @return array{deliverables: int, mappings: int, legacy_pruned: int}
     */
    public function seedStreamlinedBaseline(string $fixturePath): array
    {
        if (!is_file($fixturePath)) {
            return ['deliverables' => 0, 'mappings' => 0, 'legacy_pruned' => 0];
        }
        $raw = file_get_contents($fixturePath);
        if ($raw === false) {
            return ['deliverables' => 0, 'mappings' => 0, 'legacy_pruned' => 0];
        }
        if (str_ends_with($fixturePath, '.gz')) {
            $decodedRaw = gzdecode($raw);
            if ($decodedRaw === false) {
                throw new \RuntimeException('Unable to decompress streamlined seed fixture: ' . $fixturePath);
            }
            $raw = $decodedRaw;
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $items = $data['deliverables'] ?? [];
        if (!is_array($items) || $items === []) {
            return ['deliverables' => 0, 'mappings' => 0, 'legacy_pruned' => 0];
        }

        $this->ensureStatutoryBlockerSections();

        $officerMap = [];
        foreach ($this->pdo->query('SELECT officer_id, full_name FROM officers')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $officerMap[strtoupper((string) $row['full_name'])] = (int) $row['officer_id'];
        }
        $fallbackOfficerId = reset($officerMap) ?: 1;

        $sectionMap = [];
        foreach ($this->pdo->query('SELECT section_id, section_code FROM instrument_sections')->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $sectionMap[(string) $row['section_code']] = (int) $row['section_id'];
        }

        $defaultCycleId = (int) ($this->pdo->query('SELECT cycle_id FROM compliance_cycles ORDER BY is_default DESC, cycle_id ASC LIMIT 1')->fetchColumn() ?: 1);
        $upsertStmt = $this->pdo->prepare(
            "INSERT INTO v3_deliverables (
                cycle_id, deliverable_key, ltr_code, item_code, eval_area, finding_summary,
                required_artifact, requirement_description, doc_code, eval_citation,
                program_scope, task_type, lead_officer_id, co_owner_officer_id,
                joint_role_hint, target_gate_date,
                for_review_url, for_review_drive_id, finalized_url, finalized_drive_id
             ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                ltr_code = VALUES(ltr_code),
                item_code = VALUES(item_code),
                eval_area = VALUES(eval_area),
                finding_summary = VALUES(finding_summary),
                required_artifact = VALUES(required_artifact),
                requirement_description = VALUES(requirement_description),
                doc_code = VALUES(doc_code),
                eval_citation = VALUES(eval_citation),
                program_scope = VALUES(program_scope),
                task_type = VALUES(task_type),
                lead_officer_id = VALUES(lead_officer_id),
                co_owner_officer_id = VALUES(co_owner_officer_id),
                joint_role_hint = VALUES(joint_role_hint),
                target_gate_date = VALUES(target_gate_date),
                for_review_url = VALUES(for_review_url),
                for_review_drive_id = VALUES(for_review_drive_id),
                finalized_url = VALUES(finalized_url),
                finalized_drive_id = VALUES(finalized_drive_id)"
        );

        $idLookup = $this->pdo->prepare('SELECT deliverable_id FROM v3_deliverables WHERE cycle_id = ? AND deliverable_key = ? LIMIT 1');
        $delMapStmt = $this->pdo->prepare('DELETE FROM v4_deliverable_criteria_map WHERE deliverable_id = ?');
        $insMapStmt = $this->pdo->prepare('INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, section_id, program_code) VALUES (?, ?, ?)');
        $chkInsightStmt = $this->pdo->prepare("SELECT COUNT(*) FROM v4_deliverable_comments WHERE deliverable_id = ? AND tag IN ('Review Insight', 'Blocker / Issue') AND archived_at IS NULL");
        $insInsightStmt = $this->pdo->prepare('INSERT INTO v4_deliverable_comments (deliverable_id, officer_id, tag, body) VALUES (?, ?, ?, ?)');

        $delivCount = 0;
        $mapCount = 0;
        $insightCount = 0;
        $keptKeys = [];

        foreach ($items as $d) {
            $key = (string) ($d['deliverable_key'] ?? '');
            if ($key === '') {
                continue;
            }
            $keptKeys[] = $key;
            $leadName = strtoupper((string) ($d['lead_officer_name'] ?? ''));
            $leadId = $officerMap[$leadName] ?? $fallbackOfficerId;
            $coName = strtoupper((string) ($d['co_owner_officer_name'] ?? ''));
            $coId = $coName !== '' ? ($officerMap[$coName] ?? null) : null;

            $upsertStmt->execute([
                $defaultCycleId,
                $key,
                (string) ($d['ltr_code'] ?? ''),
                (string) ($d['item_code'] ?? ''),
                (string) ($d['eval_area'] ?? ''),
                (string) ($d['finding_summary'] ?? ''),
                (string) ($d['required_artifact'] ?? ''),
                $d['requirement_description'] ?? null,
                (string) ($d['doc_code'] ?? ''),
                (string) ($d['eval_citation'] ?? ''),
                (string) ($d['program_scope'] ?? 'ALL'),
                (string) ($d['task_type'] ?? 'DOCUMENT'),
                $leadId,
                $coId,
                (string) ($d['joint_role_hint'] ?? ''),
                (string) ($d['target_gate_date'] ?? '2027-01-09'),
                (string) ($d['for_review_url'] ?? ''),
                (string) ($d['for_review_drive_id'] ?? ''),
                (string) ($d['finalized_url'] ?? ''),
                (string) ($d['finalized_drive_id'] ?? ''),
            ]);
            $delivCount++;

            $idLookup->execute([$defaultCycleId, $key]);
            $did = (int) ($idLookup->fetchColumn() ?: 0);
            if ($did <= 0) {
                continue;
            }
            $delMapStmt->execute([$did]);
            foreach ($d['mappings'] ?? [] as $m) {
                $secId = $sectionMap[(string) ($m['section_code'] ?? '')] ?? 0;
                $prog = (string) ($m['program_code'] ?? '');
                if ($secId > 0 && $prog !== '') {
                    $insMapStmt->execute([$did, $secId, $prog]);
                    $mapCount += $insMapStmt->rowCount();
                }
            }
            $insights = $d['review_insights'] ?? [];
            if (is_array($insights) && $insights !== []) {
                $chkInsightStmt->execute([$did]);
                if ((int) $chkInsightStmt->fetchColumn() === 0) {
                    foreach ($insights as $ins) {
                        $body = trim((string) ($ins['body'] ?? ''));
                        if ($body === '') {
                            continue;
                        }
                        $authName = strtoupper((string) ($ins['author_name'] ?? ''));
                        $authId = $authName !== '' ? ($officerMap[$authName] ?? $fallbackOfficerId) : $fallbackOfficerId;
                        $insInsightStmt->execute([$did, $authId, 'Review Insight', $body]);
                        $insightCount++;
                    }
                }
            }
        }

        $legacyPruned = 0;
        if ($keptKeys !== []) {
            $placeholders = implode(',', array_fill(0, count($keptKeys), '?'));
            $legacyIdsStmt = $this->pdo->prepare(
                "SELECT deliverable_id FROM v3_deliverables WHERE deliverable_key LIKE 'ACTS-2026-LTR-%' AND deliverable_key NOT IN ($placeholders)"
            );
            $legacyIdsStmt->execute($keptKeys);
            $legacyIds = array_map('intval', $legacyIdsStmt->fetchAll(PDO::FETCH_COLUMN));
            if ($legacyIds !== []) {
                $idPlaceholders = implode(',', array_fill(0, count($legacyIds), '?'));
                $this->pdo->prepare("DELETE FROM v4_deliverable_criteria_map WHERE deliverable_id IN ($idPlaceholders)")->execute($legacyIds);
                $delStmt = $this->pdo->prepare("DELETE FROM v3_deliverables WHERE deliverable_id IN ($idPlaceholders)");
                $delStmt->execute($legacyIds);
                $legacyPruned = $delStmt->rowCount();
            }
        }

        return ['deliverables' => $delivCount, 'mappings' => $mapCount, 'insights_seeded' => $insightCount, 'legacy_pruned' => $legacyPruned];
    }

    /**
     * Standardizes CHED RQAT Team evaluation remarks as Review Insight in v4_deliverable_comments.
     */
    private function standardizeRqatRemarksTag(): int
    {
        $sql = "UPDATE v4_deliverable_comments
                SET tag = 'Review Insight'
                WHERE tag = 'Blocker / Issue'
                  AND (body LIKE '[CHED-NCR %' OR body LIKE '[Not Complied]%' OR body LIKE '[ACTS-%')";
        return $this->pdo->exec($sql) ?: 0;
    }

    /**
     * Removes duplicate NULL-scope officer_roles rows caused by NULL != NULL in UNIQUE indexes.
     */
    private function deduplicateOfficerRoles(): int
    {
        $sql = 'DELETE r1 FROM officer_roles r1
                INNER JOIN officer_roles r2
                    ON r1.officer_id = r2.officer_id
                   AND r1.role_code = r2.role_code
                   AND r1.institute_scope IS NULL
                   AND r2.institute_scope IS NULL
                   AND r1.officer_role_id > r2.officer_role_id';
        return $this->pdo->exec($sql) ?: 0;
    }

    /**
     * Populates separated name parts, honorifics, credentials, and committee designations idempotently.
     */
    private function backfillOfficerNamesAndDesignations(): int
    {
        if ($this->pdo->query("SHOW COLUMNS FROM officers LIKE 'first_name'")->fetchColumn() === false) {
            return 0;
        }
        $presets = [
            'MALIGAYA, DENNIS' => ['honorific' => 'DR.', 'first_name' => 'DENNIS', 'middle_name' => 'E.', 'last_name' => 'MALIGAYA', 'credentials' => '', 'committee_designation' => 'Chair, RQAT Compliance Steering Committee'],
            'VALERA, IGNA ANA' => ['honorific' => 'DR.', 'first_name' => 'IGNA ANA', 'middle_name' => '', 'last_name' => 'VALERA', 'credentials' => '', 'committee_designation' => 'Vice-Chair, RQAT Compliance Steering Committee'],
            'YAMSON, ROCLYN' => ['honorific' => 'MR.', 'first_name' => 'ROCLYN', 'middle_name' => 'B.', 'last_name' => 'YAMSON', 'credentials' => '', 'committee_designation' => 'Vice-Chair, RQAT Compliance Steering Committee'],
            'CARANDANG, PEARL' => ['honorific' => 'MS.', 'first_name' => 'JOANE PEARL', 'middle_name' => 'G.', 'last_name' => 'CARANDANG', 'credentials' => '', 'committee_designation' => 'BSCS Program Chair, Institute of Information and Communication Technology (IICT)'],
            'SUAREZ, ANGELO' => ['honorific' => 'MR.', 'first_name' => 'ANGELO', 'middle_name' => '', 'last_name' => 'SUAREZ', 'credentials' => '', 'committee_designation' => 'BSIS Program Chair, Institute of Information and Communication Technology (IICT)'],
            'BUENAVENTURA, CAREN MAE' => ['honorific' => 'MS.', 'first_name' => 'CAREN MAE', 'middle_name' => '', 'last_name' => 'BUENAVENTURA', 'credentials' => '', 'committee_designation' => 'Secretariat, RQAT Compliance Steering Committee'],
            'TIGNO, JOSHUA' => ['honorific' => 'MR.', 'first_name' => 'JOSHUA', 'middle_name' => '', 'last_name' => 'TIGNO', 'credentials' => 'CpE, MIT', 'committee_designation' => 'Secretariat, RQAT Compliance Steering Committee'],
        ];
        $rows = $this->pdo->query("SELECT officer_id, full_name, first_name, last_name FROM officers")->fetchAll(PDO::FETCH_ASSOC);
        $upd = $this->pdo->prepare(
            "UPDATE officers
             SET first_name = ?, middle_name = ?, last_name = ?, honorific = ?, credentials = ?, committee_designation = ?
             WHERE officer_id = ?"
        );
        $updated = 0;
        foreach ($rows as $row) {
            if (trim((string) $row['first_name']) !== '' || trim((string) $row['last_name']) !== '') {
                continue;
            }
            $key = strtoupper(trim((string) $row['full_name']));
            if (isset($presets[$key])) {
                $p = $presets[$key];
                $upd->execute([$p['first_name'], $p['middle_name'], $p['last_name'], $p['honorific'], $p['credentials'], $p['committee_designation'], (int) $row['officer_id']]);
                $updated += $upd->rowCount();
                continue;
            }
            if (str_contains($key, ',')) {
                [$last, $first] = array_pad(explode(',', $key, 2), 2, '');
                $first = trim($first);
                $last = trim($last);
            } else {
                $parts = preg_split('/\s+/', $key) ?: [];
                $last = count($parts) > 1 ? (string) array_pop($parts) : $key;
                $first = trim(implode(' ', $parts));
            }
            $upd->execute([$first, '', $last, '', '', '', (int) $row['officer_id']]);
            $updated += $upd->rowCount();
        }
        return $updated;
    }
}
