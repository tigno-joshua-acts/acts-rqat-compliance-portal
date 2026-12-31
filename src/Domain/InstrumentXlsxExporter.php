<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;
use ZipArchive;

final class InstrumentXlsxExporter
{
    private const PDF_EXPORT_SCRIPT = 'c:\\2026RQAT\\.agents\\skills\\rqat-artifact-and-audit-engine\\scripts\\export_readonly_pdf.ps1';

    private const PROGRAM_TITLES = [
        'BSCS' => 'Bachelor of Science in Computer Science (BSCS)',
        'BSEMC' => 'Bachelor of Science in Entertainment and Multimedia Computing (BSEMC)',
        'BSIS' => 'Bachelor of Science in Information Systems (BSIS)',
    ];

    private const OFFICIAL_AREA_LABELS = [
        'APPLICATION' => 'APPLICATION',
        'ESTABLISHMENT' => 'ESTABLISHMENT',
        'SITE_OWNERSHIP' => 'SITE OWNERSHIP',
        'OCCUPANCY_AND_SAFETY_PERMITS' => 'OCCUPANCY AND SAFETY PERMITS',
        'FEASIBILITY' => 'FEASIBILITY',
        'OTHER_OPERATIONAL_ASPECTS' => 'OTHER OPERATIONAL ASPECTS',
        'TUITION_AND_OTHER_FEES' => 'TUITION AND OTHER FEES',
        'LIBRARY_CMO_22_S2021' => 'LIBRARY (CMO NO. 22 S. 2021)',
        'GUIDANCE_AND_SAS_CMO_09_S2013' => 'GUIDANCE SERVICES (CMO No. 9, s. 2013)',
        'PAYMENT' => 'PAYMENT',
        'ADMINISTRATION' => 'ADMINISTRATION',
        'FACULTY' => 'FACULTY',
        'QUALIFICATIONS_OF_FACULTY' => 'QUALIFICATIONS OF FACULTY',
        'LOAD' => 'LOAD',
        'FACULTY_SUPPORT' => 'FACULTY SUPPORT',
        'CURRICULUM' => 'CURRICULUM',
        'ADDITIONAL_MATH_REQUIREMENT' => 'ADDITIONAL MATH REQUIREMENT',
        'PRACTICUM_OJT' => 'PRACTICUM/OJT',
        'THESIS_CAPSTONE_AND_OBE_SYLLABI' => 'THESIS / CAPSTONE PROJECT (6 units)',
        'LABORATORY' => 'Laboratory (CMO 25 S. 2015)',
        'COMPLIANCE_OF_HEIS_OBE_ISA' => 'Compliance of HEIs',
        'IPR_POLICY' => 'Presence of Intellectual Property Rights Policy',
    ];

    public static function officialAreaLabel(string $sectionCode): string
    {
        $key = strtoupper(trim($sectionCode));
        return self::OFFICIAL_AREA_LABELS[$key] ?? str_replace('_', ' ', $key);
    }

    /**
     * Program-specific RQAT Evaluation Team signatories verified from the official CHED-NCR Evaluation Tools.
     *
     * @return array{0: string, 1: string}
     */
    public static function programEvaluators(string $programCode): array
    {
        return match (strtoupper(trim($programCode))) {
            'BSCS' => ['DR. ARLENE R. CABALLERO', 'DR. REJAN L. TADEO'],
            'BSIS' => ['DR. ARLENE R. CABALLERO', 'MR. EDWARD D. BUSTILLOS'],
            default => ['MR. EDWARD D. BUSTILLOS', 'DR. REJAN L. TADEO'],
        };
    }

    private const CHED_LOGO_PATH = __DIR__ . '/../../public/assets/ched-logo.jpg';
    private const BAGONG_LOGO_PATH = __DIR__ . '/../../public/assets/bagong-pilipinas-logo.jpg';

    /**
     * @param array<string, mixed> $rollup
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $deliverables
     * @param array<int, list<array<string, mixed>>> $bySection
     * @param array<int, list<array<string, mixed>>> $findingsBySection
     */
    public function exportXlsx(
        array $rollup,
        array $rows,
        string $outPath,
        array $deliverables = [],
        array $bySection = [],
        array $findingsBySection = [],
        bool $instrumentSheetOnly = false
    ): string {
        $progCode = strtoupper((string) ($rollup['program_code'] ?? 'BSCS'));
        $progTitle = self::PROGRAM_TITLES[$progCode] ?? (string) ($rollup['program_title'] ?? $progCode);
        $stageLabel = match (strtoupper((string) ($rollup['stage'] ?? 'GP'))) {
            'GR' => 'GOVERNMENT RECOGNITION',
            'RENEWAL' => 'RENEWAL OF PERMIT',
            default => 'INITIAL PERMIT',
        };

        [$instRows, $instMerges, $instHeights] = $this->buildOfficialInstrumentGrid(
            $progCode,
            $progTitle,
            $stageLabel,
            $rollup,
            $rows,
            $bySection,
            $findingsBySection
        );

        $zip = new ZipArchive();
        if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create .xlsx archive.', 500);
        }

        $hasLogos = is_file(self::CHED_LOGO_PATH) && is_file(self::BAGONG_LOGO_PATH);
        $sheets = [
            ['name' => 'CHED Evaluation Instrument', 'xml' => $this->buildStyledSheetXml($instRows, $instMerges, $instHeights, [18, 34, 34, 28, 11, 11, 26], true, $hasLogos)],
        ];

        if (!$instrumentSheetOnly) {
            $areas = $rollup['areas'] ?? [];
            $summaryRows = [
                [['v' => 'ACTS Colleges — CHED-NCR Evaluation Instrument (' . $progCode . ')', 's' => 7], ['v' => '', 's' => 7]],
                [['v' => 'Program Code', 's' => 5], ['v' => $progCode, 's' => 6]],
                [['v' => 'Program Title', 's' => 5], ['v' => $progTitle, 's' => 6]],
                [['v' => 'Stage', 's' => 5], ['v' => (string) ($rollup['stage'] ?? 'GP'), 's' => 6]],
                [['v' => 'Overall Compliance %', 's' => 5], ['v' => (string) ($rollup['overall_pct'] ?? 0) . '%', 's' => 6]],
                [['v' => 'Statutory Blockers %', 's' => 5], ['v' => (string) ($areas['statutory_blockers']['pct'] ?? 0) . '%', 's' => 6]],
                [['v' => 'Part I General %', 's' => 5], ['v' => (string) ($areas['part_1_general']['pct'] ?? 0) . '%', 's' => 6]],
                [['v' => 'Part II Program %', 's' => 5], ['v' => (string) ($areas['part_2_program']['pct'] ?? 0) . '%', 's' => 6]],
                [['v' => 'CAPA Remediation %', 's' => 5], ['v' => (string) ($areas['capa_remediation']['pct'] ?? 0) . '%', 's' => 6]],
                [['v' => 'CHED-NCR Recommendation', 's' => 5], ['v' => 'Compliance submission for ' . $progTitle . ' on or before January 28, 2027.', 's' => 6]],
            ];
            $sheets[] = ['name' => 'Summary and Area Pct', 'xml' => $this->buildStyledSheetXml($summaryRows, ['A1:B1'], [], [28, 60], false)];

            $ltrRows = [[
                ['v' => 'Code', 's' => 8],
                ['v' => 'Type', 's' => 8],
                ['v' => 'Document / Execution Task', 's' => 8],
                ['v' => 'Program Scope', 's' => 8],
                ['v' => 'Status', 's' => 8],
                ['v' => 'Lead PIC', 's' => 8],
                ['v' => 'Working Folder URL', 's' => 8],
                ['v' => 'Finalized PDF URL', 's' => 8],
            ]];
            foreach ($deliverables as $d) {
                $ltrRows[] = [
                    ['v' => (string) ($d['doc_code'] ?: $d['item_code'] ?? ''), 's' => 9],
                    ['v' => (string) ($d['task_type'] ?? 'DOCUMENT'), 's' => 10],
                    ['v' => (string) ($d['required_artifact'] ?? ''), 's' => 10],
                    ['v' => (string) ($d['program_scope'] ?? $progCode), 's' => 10],
                    ['v' => (string) ($d['v4_status'] ?? $d['stage'] ?? 'Not Started'), 's' => 12],
                    ['v' => (string) ($d['lead_name'] ?? ''), 's' => 10],
                    ['v' => (string) ($d['for_review_url'] ?? ''), 's' => 11],
                    ['v' => (string) ($d['finalized_url'] ?? ''), 's' => 11],
                ];
            }
            $sheets[] = ['name' => 'Deliverables Manifest', 'xml' => $this->buildStyledSheetXml($ltrRows, [], [], [16, 13, 38, 14, 14, 22, 38, 38], true)];
        }

        $ctOverrides = '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.main+xml"/>'
            . '<Override PartName="/xl/styles.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.styles+xml"/>';
        if ($hasLogos) {
            $ctOverrides .= '<Override PartName="/xl/drawings/drawing1.xml" ContentType="application/vnd.openxmlformats-officedocument.drawing+xml"/>';
            $zip->addFile(self::CHED_LOGO_PATH, 'xl/media/image1.jpg');
            $zip->addFile(self::BAGONG_LOGO_PATH, 'xl/media/image2.jpg');
            $zip->addFromString('xl/drawings/drawing1.xml', $this->buildDrawingXml());
            $zip->addFromString('xl/drawings/_rels/drawing1.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image1.jpg"/>'
                . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/image" Target="../media/image2.jpg"/>'
                . '</Relationships>');
            $zip->addFromString('xl/worksheets/_rels/sheet1.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
                . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
                . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/drawing" Target="../drawings/drawing1.xml"/>'
                . '</Relationships>');
        }
        $wbSheets = '';
        $wbRels = '';
        foreach ($sheets as $idx => $s) {
            $n = $idx + 1;
            $ctOverrides .= '<Override PartName="/xl/worksheets/sheet' . $n . '.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>';
            $wbSheets .= '<sheet name="' . htmlspecialchars($s['name'], ENT_XML1 | ENT_QUOTES, 'UTF-8') . '" sheetId="' . $n . '" r:id="rId' . $n . '"/>';
            $wbRels .= '<Relationship Id="rId' . $n . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet' . $n . '.xml"/>';
            $zip->addFromString('xl/worksheets/sheet' . $n . '.xml', $s['xml']);
        }
        $styleRelId = 'rId' . (count($sheets) + 1);
        $wbRels .= '<Relationship Id="' . $styleRelId . '" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/styles" Target="styles.xml"/>';

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . ($hasLogos ? '<Default Extension="jpg" ContentType="image/jpeg"/>' : '')
            . $ctOverrides
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>' . $wbSheets . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">' . $wbRels . '</Relationships>');
        $zip->addFromString('xl/styles.xml', $this->buildStylesXml());
        $zip->close();

        return $outPath;
    }

    /**
     * @param array<string, mixed> $rollup
     * @param list<array<string, mixed>> $rows
     * @param list<array<string, mixed>> $deliverables
     * @param array<int, list<array<string, mixed>>> $bySection
     * @param array<int, list<array<string, mixed>>> $findingsBySection
     */
    public function exportPdf(
        array $rollup,
        array $rows,
        string $pdfPath,
        array $deliverables = [],
        array $bySection = [],
        array $findingsBySection = []
    ): string {
        $xlsxPath = $pdfPath . '.xlsx';
        $this->exportXlsx($rollup, $rows, $xlsxPath, $deliverables, $bySection, $findingsBySection, true);

        $converted = false;
        if (PHP_OS_FAMILY === 'Windows' && is_file(self::PDF_EXPORT_SCRIPT)) {
            $proc = proc_open(
                ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', self::PDF_EXPORT_SCRIPT, '-InputPath', $xlsxPath, '-OutputPath', $pdfPath],
                [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (is_resource($proc)) {
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($proc) === 0 && is_file($pdfPath) && filesize($pdfPath) > 0) {
                    $converted = true;
                }
            }
        }
        if (is_file($xlsxPath)) {
            unlink($xlsxPath);
        }

        if (!$converted) {
            $progCode = strtoupper((string) ($rollup['program_code'] ?? 'BSCS'));
            $progTitle = self::PROGRAM_TITLES[$progCode] ?? (string) ($rollup['program_title'] ?? $progCode);
            $lines = [
                'COMMISSION ON HIGHER EDUCATION - NATIONAL CAPITAL REGION',
                'EVALUATION INSTRUMENT INFORMATION | TECHNOLOGY EDUCATION (CMO 25, S. 2015)',
                'HEI: ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL AND COLLEGES, INC. (ACTS COLLEGES)',
                'PROGRAM: ' . $progTitle . ' | STAGE: ' . ($rollup['stage'] ?? 'GP') . ' | OVERALL: ' . ($rollup['overall_pct'] ?? 0) . '%',
                '==============================================================================================================',
            ];
            foreach (['PART_I' => 'PART I: GENERAL REQUIREMENTS', 'PART_II' => 'PART II: PROGRAM (CMO NO. 25, S. 2015)'] as $pt => $banner) {
                $lines[] = '';
                $lines[] = $banner;
                $lines[] = '--------------------------------------------------------------------------------------------------------------';
                foreach ($rows as $r) {
                    if ((string) ($r['part_type'] ?? '') !== $pt) {
                        continue;
                    }
                    $sid = (int) ($r['section_id'] ?? 0);
                    $status = (string) ($r['display_status'] ?? $r['effective_status'] ?? $r['status'] ?? 'PENDING');
                    $lines[] = substr((string) $r['section_code'] . ' | ' . ($r['title'] ?? '') . ' [' . $status . ']', 0, 108);
                    foreach ($bySection[$sid] ?? [] as $d) {
                        $url = (string) ($d['finalized_url'] ?: $d['for_review_url'] ?: '');
                        $lines[] = '   - ' . ($d['doc_code'] ?: $d['item_code']) . ' (' . ($d['v4_status'] ?? 'Not Started') . ')' . ($url !== '' ? ' ' . $url : '');
                    }
                    if (!empty($r['evidence_notes'])) {
                        $lines[] = '   Obs: ' . substr((string) $r['evidence_notes'], 0, 100);
                    }
                    foreach ($findingsBySection[$sid] ?? [] as $fn) {
                        $lines[] = '   Rec [' . $fn['tag'] . ']: ' . substr((string) $fn['body'], 0, 96);
                    }
                }
            }
            $evaluators = self::programEvaluators($progCode);
            $lines[] = '';
            $lines[] = 'Evaluated by: ' . $evaluators[0] . ' | ' . $evaluators[1] . ' | MARIDEL T. NEGRADAS (CHED NCR ES II)';
            $lines[] = 'Conforme: MR. ROCLYN B. YAMSON (Dean, IICT) | PASTOR JAYVIE G. VALENZUELA (HR Head) | Date: Dec. 10, 2026';
            file_put_contents($pdfPath, $this->buildMinimalPdf($lines));
        }

        return $pdfPath;
    }

    /**
     * @param array<string, mixed> $rollup
     * @param list<array<string, mixed>> $rows
     * @param array<int, list<array<string, mixed>>> $bySection
     * @param array<int, list<array<string, mixed>>> $findingsBySection
     * @return array{0: list<list<array{v: string, s: int}>>, 1: list<string>, 2: array<int, float>}
     */
    private function buildOfficialInstrumentGrid(
        string $progCode,
        string $progTitle,
        string $stageLabel,
        array $rollup,
        array $rows,
        array $bySection,
        array $findingsBySection
    ): array {
        $grid = [];
        $merges = [];
        $heights = [];
        $addRow = static function (array $cells, ?float $height = null) use (&$grid, &$heights): int {
            $r = count($grid) + 1;
            $grid[] = array_pad($cells, 7, ['v' => '', 's' => 0]);
            if ($height !== null) {
                $heights[$r] = $height;
            }
            return $r;
        };

        // Header Block
        $r = $addRow([['v' => 'Revised as of May 28, 2025', 's' => 1]], 16);
        $merges[] = "A{$r}:G{$r}";
        $r = $addRow([['v' => 'COMMISSION ON HIGHER EDUCATION', 's' => 18]], 20);
        $merges[] = "A{$r}:G{$r}";
        $r = $addRow([['v' => 'NATIONAL CAPITAL REGION', 's' => 2]], 20);
        $merges[] = "A{$r}:G{$r}";
        $r = $addRow([['v' => 'EVALUATION INSTRUMENT INFORMATION', 's' => 3]], 18);
        $merges[] = "A{$r}:G{$r}";
        $r = $addRow([['v' => 'TECHNOLOGY EDUCATION', 's' => 3]], 18);
        $merges[] = "A{$r}:G{$r}";
        $r = $addRow([['v' => '(Based on the Policies, Standards and Guidelines of CMO 25, S. 2015)', 's' => 4]], 16);
        $merges[] = "A{$r}:G{$r}";
        $addRow([], 8);

        // HEI Metadata Grid (Cols A:B label, C value, D label, E:G value)
        $metaRows = [
            ['NAME OF HEI:', 'ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL AND COLLEGES, INC. (ACTS COLLEGES)', 'DATE APPLIED:', '06/19/2026'],
            ['ADDRESS:', 'CHICO STREET, NORTH SIGNAL VILLAGE, TAGUIG CITY', 'DATE OF EVALUATION / INSPECTION:', 'December 10, 2026'],
            ["TYPE OF GOV'T AUTHORITY BEING APPLIED FOR:", $stageLabel, 'PERSON IN-CHARGE:', 'MR. ROCLYN YAMSON / MS. VANESSA N. CAINDOY'],
            ['EFFECTIVITY:', 'AY 2027-2028', 'CONTACT INFORMATION:', '+63.924.461.2017'],
        ];
        foreach ($metaRows as $mr) {
            $r = $addRow([
                ['v' => $mr[0], 's' => 5],
                ['v' => '', 's' => 5],
                ['v' => $mr[1], 's' => 6],
                ['v' => $mr[2], 's' => 5],
                ['v' => $mr[3], 's' => 6],
                ['v' => '', 's' => 6],
                ['v' => '', 's' => 6],
            ], 26);
            $merges[] = "A{$r}:B{$r}";
            $merges[] = "E{$r}:G{$r}";
        }
        $addRow([], 8);

        // Program Row
        $r = $addRow([
            ['v' => 'PROGRAM:', 's' => 5],
            ['v' => '', 's' => 5],
            ['v' => $progTitle, 's' => 9],
            ['v' => 'SPECIALIZATION (if any):', 's' => 5],
            ['v' => '', 's' => 6],
            ['v' => '', 's' => 6],
            ['v' => '', 's' => 6],
        ], 26);
        $merges[] = "A{$r}:B{$r}";
        $merges[] = "E{$r}:G{$r}";
        $addRow([], 8);

        // PART I: GENERAL REQUIREMENTS
        $r = $addRow(array_fill(0, 7, ['v' => '', 's' => 7]), 20);
        $grid[$r - 1][0] = ['v' => 'PART I: GENERAL REQUIREMENTS', 's' => 7];
        $merges[] = "A{$r}:G{$r}";

        $r = $addRow([
            ['v' => 'AREAS', 's' => 8],
            ['v' => 'MINIMUM REQUIREMENTS', 's' => 8],
            ['v' => "DOCUMENTS REQUIRED\n(INSERT LINKS TO SUPPORTING DOCUMENTS)", 's' => 8],
            ['v' => 'OBSERVATIONS', 's' => 8],
            ['v' => "COMPLIED OR\nNOT COMPLIED", 's' => 8],
            ['v' => '', 's' => 8],
            ['v' => "REMARKS /\nRECOMMENDATIONS /\nSUGGESTIONS", 's' => 8],
        ], 34);
        $merges[] = "E{$r}:F{$r}";

        $part1 = array_values(array_filter($rows, static fn (array $row): bool => (string) ($row['part_type'] ?? '') === 'PART_I' && !str_starts_with(strtoupper((string) ($row['section_code'] ?? '')), 'SB-')));
        foreach ($part1 as $sec) {
            $sid = (int) ($sec['section_id'] ?? 0);
            $secDelivs = $bySection[$sid] ?? [];
            $docsText = $this->formatDocsCell($secDelivs, (string) ($sec['drive_url'] ?? ''));
            $obsText = trim((string) ($sec['evidence_notes'] ?? ''));
            $recText = $this->formatRemarksCell($findingsBySection[$sid] ?? [], $progCode);
            $status = $this->resolveSectionStatus($sec, $secDelivs);
            $statusLabel = match ($status) {
                'COMPLIED' => 'Complied',
                'NOT_COMPLIED' => 'Not Complied',
                'IN_PROGRESS' => 'For Review / Drafting',
                default => '',
            };

            $minReq = (string) ($sec['title'] ?? '');
            if (!empty($sec['governing_basis'])) {
                $minReq .= "\n(" . $sec['governing_basis'] . ')';
            }

            $r = $addRow([
                ['v' => self::officialAreaLabel((string) ($sec['section_code'] ?? '')), 's' => 9],
                ['v' => $minReq, 's' => 10],
                ['v' => $docsText, 's' => $docsText !== '' ? 11 : 10],
                ['v' => $obsText, 's' => 10],
                ['v' => $statusLabel, 's' => 12],
                ['v' => '', 's' => 12],
                ['v' => $recText, 's' => 10],
            ], $this->estimateRowHeight([$minReq, $docsText, $obsText, $recText]));
            $merges[] = "E{$r}:F{$r}";
        }

        $addRow([], 10);

        // PART II: PROGRAM (CMO NO. 25, S. 2015)
        $r = $addRow(array_fill(0, 7, ['v' => '', 's' => 7]), 20);
        $grid[$r - 1][0] = ['v' => 'PART II: PROGRAM (CMO NO. 25, S. 2015)', 's' => 7];
        $merges[] = "A{$r}:G{$r}";

        $addRow([
            ['v' => "AREAS OF\nEVALUATION", 's' => 8],
            ['v' => 'MINIMUM STANDARDS', 's' => 8],
            ['v' => "DOCUMENTS REQUIRED\n(INSERT LINKS TO SUPPORTING DOCUMENTS)", 's' => 8],
            ['v' => "ANALYSIS OF ACTUAL\nSITUATION/OBSERVATION", 's' => 8],
            ['v' => 'COMPLIED', 's' => 8],
            ['v' => 'NOT COMPLIED', 's' => 8],
            ['v' => "RECOMMENDATION/\nREMARKS", 's' => 8],
        ], 34);

        $part2 = array_values(array_filter($rows, static fn (array $row): bool => (string) ($row['part_type'] ?? '') !== 'PART_I' && !str_starts_with(strtoupper((string) ($row['section_code'] ?? '')), 'SB-')));
        foreach ($part2 as $sec) {
            $sid = (int) ($sec['section_id'] ?? 0);
            $secDelivs = $bySection[$sid] ?? [];
            $docsText = $this->formatDocsCell($secDelivs, (string) ($sec['drive_url'] ?? ''));
            $obsText = trim((string) ($sec['evidence_notes'] ?? ''));
            $recText = $this->formatRemarksCell($findingsBySection[$sid] ?? [], $progCode);
            $status = $this->resolveSectionStatus($sec, $secDelivs);

            $minStd = (string) ($sec['title'] ?? '');
            if (!empty($sec['governing_basis'])) {
                $minStd .= "\n(" . $sec['governing_basis'] . ')';
            }

            $addRow([
                ['v' => self::officialAreaLabel((string) ($sec['section_code'] ?? '')), 's' => 9],
                ['v' => $minStd, 's' => 10],
                ['v' => $docsText, 's' => $docsText !== '' ? 11 : 10],
                ['v' => $obsText, 's' => 10],
                ['v' => $status === 'COMPLIED' ? '✔' : '', 's' => 12],
                ['v' => $status === 'NOT_COMPLIED' ? '✔' : '', 's' => 12],
                ['v' => $recText, 's' => 10],
            ], $this->estimateRowHeight([$minStd, $docsText, $obsText, $recText]));
        }

        // Recommendation & Sign-off Footer
        $addRow([], 10);
        $pct = (float) ($rollup['overall_pct'] ?? 0);
        $recStmt = $pct >= 100.0
            ? "RECOMMENDATION: Full compliance verified for {$progTitle}. Recommended for issuance of authority."
            : "RECOMMENDATION: The issuance of the {$stageLabel} for the {$progTitle} program is held in abeyance pending resolution of the noted deficiencies. The HEI is hereby advised to submit its compliance on or before January 28, 2027.";
        $r = $addRow([['v' => $recStmt, 's' => 17]], 34);
        $merges[] = "A{$r}:G{$r}";
        $addRow([], 8);

        $r = $addRow([['v' => 'Evaluated by:', 's' => 17]], 18);
        $merges[] = "A{$r}:G{$r}";
        $addRow([], 14);

        $evaluators = self::programEvaluators($progCode);
        $r = $addRow([
            ['v' => $evaluators[0], 's' => 15], ['v' => '', 's' => 15], ['v' => '', 's' => 15],
            ['v' => '', 's' => 0],
            ['v' => $evaluators[1], 's' => 15], ['v' => '', 's' => 15], ['v' => '', 's' => 15],
        ], 16);
        $merges[] = "A{$r}:C{$r}";
        $merges[] = "E{$r}:G{$r}";
        $r = $addRow([
            ['v' => 'RQAT MEMBER', 's' => 16], ['v' => '', 's' => 0], ['v' => '', 's' => 0],
            ['v' => '', 's' => 0],
            ['v' => 'RQAT MEMBER', 's' => 16], ['v' => '', 's' => 0], ['v' => '', 's' => 0],
        ], 16);
        $merges[] = "A{$r}:C{$r}";
        $merges[] = "E{$r}:G{$r}";
        $addRow([], 14);

        $r = $addRow([
            ['v' => '', 's' => 15], ['v' => '', 's' => 15], ['v' => '', 's' => 15],
            ['v' => '', 's' => 0],
            ['v' => 'MARIDEL T. NEGRADAS', 's' => 15], ['v' => '', 's' => 15], ['v' => '', 's' => 15],
        ], 16);
        $merges[] = "A{$r}:C{$r}";
        $merges[] = "E{$r}:G{$r}";
        $r = $addRow([
            ['v' => 'RQAT MEMBER', 's' => 16], ['v' => '', 's' => 0], ['v' => '', 's' => 0],
            ['v' => '', 's' => 0],
            ['v' => 'CHED NCR Education Supervisor II / Program In-charge', 's' => 16], ['v' => '', 's' => 0], ['v' => '', 's' => 0],
        ], 16);
        $merges[] = "A{$r}:C{$r}";
        $merges[] = "E{$r}:G{$r}";
        $addRow([], 10);

        $r = $addRow([['v' => 'Conforme:', 's' => 17]], 18);
        $merges[] = "A{$r}:G{$r}";
        $addRow([], 10);
        $r = $addRow([
            ['v' => "MR. ROCLYN B. YAMSON\nDean, Institute of Information and Communications Technology\nAsian Christian Technological School and Colleges", 's' => 10],
            ['v' => '', 's' => 0], ['v' => '', 's' => 0], ['v' => '', 's' => 0],
            ['v' => "PASTOR JAYVIE G. VALENZUELA\nHR Department Head\nAsian Christian Technological School and Colleges", 's' => 10],
            ['v' => '', 's' => 0], ['v' => '', 's' => 0],
        ], 42);
        $merges[] = "A{$r}:C{$r}";
        $merges[] = "E{$r}:G{$r}";

        return [$grid, $merges, $heights];
    }

    /**
     * Derives clean section compliance state from live deliverables (or explicit NOT_COMPLIED).
     *
     * @param array<string, mixed> $sec
     * @param list<array<string, mixed>> $delivs
     */
    private function resolveSectionStatus(array $sec, array $delivs): string
    {
        $raw = strtoupper((string) ($sec['display_status'] ?? $sec['effective_status'] ?? $sec['status'] ?? 'PENDING'));
        if ($raw === 'NOT_COMPLIED' || $raw === 'NON_COMPLIANT') {
            return 'NOT_COMPLIED';
        }
        if ($delivs !== []) {
            $fin = 0;
            $active = 0;
            foreach ($delivs as $d) {
                $st = (string) ($d['v4_status'] ?? 'Not Started');
                if ($st === 'Finalized') {
                    $fin++;
                } elseif ($st === 'Drafting' || $st === 'For Review') {
                    $active++;
                }
            }
            if ($fin === count($delivs)) {
                return 'COMPLIED';
            }
            if ($fin > 0 || $active > 0) {
                return 'IN_PROGRESS';
            }
            return 'PENDING';
        }
        return $raw === 'COMPLIED' ? 'COMPLIED' : 'PENDING';
    }

    /**
     * @param list<array<string, mixed>> $delivs
     */
    private function formatDocsCell(array $delivs, string $fallbackUrl): string
    {
        $lines = [];
        foreach ($delivs as $d) {
            $code = (string) ($d['doc_code'] ?: $d['item_code'] ?? '');
            $title = (string) ($d['required_artifact'] ?? '');
            $status = (string) ($d['v4_status'] ?? 'Not Started');
            $desc = trim((string) ($d['requirement_description'] ?? ''));
            $url = (string) ($d['finalized_url'] ?: $d['for_review_url'] ?: '');
            $lines[] = '• ' . $code . ': ' . $title . ' [' . $status . ']'
                . ($desc !== '' ? "\n  (" . $desc . ')' : '')
                . ($url !== '' ? "\n  " . $url : '');
        }
        if ($lines === [] && $fallbackUrl !== '') {
            return 'Google Drive: ' . $fallbackUrl;
        }
        return implode("\n", $lines);
    }

    /**
     * @param list<array<string, mixed>> $findings
     */
    private function formatRemarksCell(array $findings, string $progCode): string
    {
        if ($findings === []) {
            return $progCode !== 'BSCS' ? '' : '';
        }
        $lines = [];
        foreach ($findings as $fn) {
            $lines[] = '[' . (string) $fn['tag'] . '] ' . (string) $fn['body'];
        }
        return implode("\n", $lines);
    }

    /**
     * @param list<string> $texts
     */
    private function estimateRowHeight(array $texts): float
    {
        $maxLines = 2;
        foreach ($texts as $t) {
            if ($t === '') {
                continue;
            }
            $lines = 0;
            foreach (explode("\n", $t) as $seg) {
                $lines += max(1, (int) ceil(mb_strlen($seg) / 42));
            }
            if ($lines > $maxLines) {
                $maxLines = $lines;
            }
        }
        return max(26.0, min(280.0, ($maxLines * 12.5) + 8.0));
    }

    /**
     * @param list<list<array{v: string, s: int}>> $grid
     * @param list<string> $merges
     * @param array<int, float> $heights
     * @param list<int|float> $colWidths
     */
    private function buildStyledSheetXml(array $grid, array $merges, array $heights, array $colWidths, bool $landscape, bool $withDrawing = false): string
    {
        $colsXml = '<cols>';
        foreach ($colWidths as $i => $w) {
            $n = $i + 1;
            $colsXml .= '<col min="' . $n . '" max="' . $n . '" width="' . $w . '" customWidth="1"/>';
        }
        $colsXml .= '</cols>';

        $rowsXml = '';
        $rIdx = 1;
        foreach ($grid as $row) {
            $cellsXml = '';
            $cIdx = 0;
            foreach ($row as $cell) {
                $col = $this->colName($cIdx);
                $escaped = htmlspecialchars($cell['v'], ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $s = (int) $cell['s'];
                $cellsXml .= '<c r="' . $col . $rIdx . '" s="' . $s . '" t="inlineStr"><is><t xml:space="preserve">' . $escaped . '</t></is></c>';
                $cIdx++;
            }
            $htAttr = isset($heights[$rIdx]) ? ' ht="' . $heights[$rIdx] . '" customHeight="1"' : '';
            $rowsXml .= '<row r="' . $rIdx . '"' . $htAttr . '>' . $cellsXml . '</row>';
            $rIdx++;
        }

        $mergeXml = '';
        if ($merges !== []) {
            $mergeXml = '<mergeCells count="' . count($merges) . '">';
            foreach ($merges as $m) {
                $mergeXml .= '<mergeCell ref="' . $m . '"/>';
            }
            $mergeXml .= '</mergeCells>';
        }

        $orient = $landscape ? 'landscape' : 'portrait';
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheetPr><pageSetUpPr fitToPage="1"/></sheetPr>'
            . $colsXml
            . '<sheetData>' . $rowsXml . '</sheetData>'
            . $mergeXml
            . '<pageMargins left="0.35" right="0.35" top="0.45" bottom="0.45" header="0.2" footer="0.2"/>'
            . '<pageSetup paperSize="1" orientation="' . $orient . '" fitToWidth="1" fitToHeight="0"/>'
            . '<headerFooter><oddHeader>&amp;R&amp;IRevised as of May 28, 2025</oddHeader><oddFooter>&amp;RPage &amp;P of &amp;N</oddFooter></headerFooter>'
            . ($withDrawing ? '<drawing r:id="rId1"/>' : '')
            . '</worksheet>';
    }

    private function buildDrawingXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<xdr:wsDr xmlns:xdr="http://schemas.openxmlformats.org/drawingml/2006/spreadsheetDrawing" xmlns:a="http://schemas.openxmlformats.org/drawingml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<xdr:oneCellAnchor>'
            . '<xdr:from><xdr:col>1</xdr:col><xdr:colOff>190500</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>19050</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="847725" cy="476250"/>'
            . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="2" name="CHED Seal"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            . '<xdr:blipFill><a:blip r:embed="rId1"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="847725" cy="476250"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            . '</xdr:pic><xdr:clientData/>'
            . '</xdr:oneCellAnchor>'
            . '<xdr:oneCellAnchor>'
            . '<xdr:from><xdr:col>4</xdr:col><xdr:colOff>190500</xdr:colOff><xdr:row>1</xdr:row><xdr:rowOff>19050</xdr:rowOff></xdr:from>'
            . '<xdr:ext cx="457200" cy="476250"/>'
            . '<xdr:pic><xdr:nvPicPr><xdr:cNvPr id="3" name="Bagong Pilipinas"/><xdr:cNvPicPr><a:picLocks noChangeAspect="1"/></xdr:cNvPicPr></xdr:nvPicPr>'
            . '<xdr:blipFill><a:blip r:embed="rId2"/><a:stretch><a:fillRect/></a:stretch></xdr:blipFill>'
            . '<xdr:spPr><a:xfrm><a:off x="0" y="0"/><a:ext cx="457200" cy="476250"/></a:xfrm><a:prstGeom prst="rect"><a:avLst/></a:prstGeom></xdr:spPr>'
            . '</xdr:pic><xdr:clientData/>'
            . '</xdr:oneCellAnchor>'
            . '</xdr:wsDr>';
    }

    private function buildStylesXml(): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<styleSheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<fonts count="9">'
            . '<font><sz val="9"/><name val="Arial"/></font>' // 0 regular
            . '<font><i/><sz val="8.5"/><name val="Arial"/></font>' // 1 italic small
            . '<font><b/><sz val="11"/><name val="Arial"/></font>' // 2 header title
            . '<font><b/><sz val="10"/><name val="Arial"/></font>' // 3 subtitle
            . '<font><sz val="8.5"/><name val="Arial"/></font>' // 4 small regular
            . '<font><b/><sz val="8.5"/><name val="Arial"/></font>' // 5 small bold
            . '<font><u/><sz val="8.5"/><color rgb="FF0563C1"/><name val="Arial"/></font>' // 6 link blue
            . '<font><b/><sz val="8.5"/><color rgb="FF166534"/><name val="Arial"/></font>' // 7 green bold
            . '<font><b/><sz val="8.5"/><color rgb="FF991B1B"/><name val="Arial"/></font>' // 8 red bold
            . '</fonts>'
            . '<fills count="6">'
            . '<fill><patternFill patternType="none"/></fill>' // 0
            . '<fill><patternFill patternType="gray125"/></fill>' // 1
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFD9D9D9"/></patternFill></fill>' // 2 banner gray
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFF2F2F2"/></patternFill></fill>' // 3 table header gray
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFDCFCE7"/></patternFill></fill>' // 4 green
            . '<fill><patternFill patternType="solid"><fgColor rgb="FFFEE2E2"/></patternFill></fill>' // 5 red
            . '</fills>'
            . '<borders count="4">'
            . '<border><left/><right/><top/><bottom/><diagonal/></border>' // 0 none
            . '<border><left style="thin"><color rgb="FF000000"/></left><right style="thin"><color rgb="FF000000"/></right><top style="thin"><color rgb="FF000000"/></top><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border>' // 1 thin box
            . '<border><left/><right/><top style="thin"><color rgb="FF000000"/></top><bottom/><diagonal/></border>' // 2 signature top line
            . '<border><left/><right/><top/><bottom style="thin"><color rgb="FF000000"/></bottom><diagonal/></border>' // 3 bottom divider line
            . '</borders>'
            . '<cellStyleXfs count="1"><xf numFmtId="0" fontId="0" fillId="0" borderId="0"/></cellStyleXfs>'
            . '<cellXfs count="19">'
            . '<xf numFmtId="0" fontId="0" fillId="0" borderId="0"/>' // 0 default
            . '<xf numFmtId="0" fontId="1" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="right" vertical="center"/></xf>' // 1 revised italic
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 2 main title
            . '<xf numFmtId="0" fontId="3" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 3 subtitle
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 4 small center
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 5 meta label
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 6 meta val
            . '<xf numFmtId="0" fontId="5" fillId="2" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="center"/></xf>' // 7 part banner
            . '<xf numFmtId="0" fontId="5" fillId="3" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 8 tbl header
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 9 cell bold
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 10 cell reg
            . '<xf numFmtId="0" fontId="6" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 11 cell link
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="1" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 12 cell center
            . '<xf numFmtId="0" fontId="7" fillId="4" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 13 complied green
            . '<xf numFmtId="0" fontId="8" fillId="5" borderId="1" applyFont="1" applyFill="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center" wrapText="1"/></xf>' // 14 non-complied red
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="2" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 15 sig name
            . '<xf numFmtId="0" fontId="4" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 16 sig role
            . '<xf numFmtId="0" fontId="5" fillId="0" borderId="0" applyFont="1" applyAlignment="1"><alignment horizontal="left" vertical="top" wrapText="1"/></xf>' // 17 bold prose
            . '<xf numFmtId="0" fontId="2" fillId="0" borderId="3" applyFont="1" applyBorder="1" applyAlignment="1"><alignment horizontal="center" vertical="center"/></xf>' // 18 header with bottom rule
            . '</cellXfs>'
            . '</styleSheet>';
    }

    private function colName(int $index): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    /**
     * Multi-page pure-PHP Landscape PDF fallback.
     *
     * @param list<string> $lines
     */
    private function buildMinimalPdf(array $lines): string
    {
        $chunks = array_chunk($lines === [] ? ['ACTS Colleges RQAT Report'] : $lines, 38);
        $pageCount = count($chunks);
        $fontObjId = 3 + ($pageCount * 2);

        $objs = [
            1 => "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
        ];
        $kids = [];
        for ($p = 0; $p < $pageCount; $p++) {
            $pageObjId = 3 + ($p * 2);
            $contentObjId = $pageObjId + 1;
            $kids[] = $pageObjId . ' 0 R';

            $stream = "BT\n/F1 9 Tf\n36 576 Td\n13.5 TL\n";
            foreach ($chunks[$p] as $i => $line) {
                $safe = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', ' ', $line) ?? '');
                $stream .= ($i === 0 ? '' : 'T* ') . '(' . $safe . ") Tj\n";
            }
            $stream .= "ET\n";

            $objs[$pageObjId] = "{$pageObjId} 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 792 612] /Contents {$contentObjId} 0 R /Resources << /Font << /F1 {$fontObjId} 0 R >> >> >>\nendobj\n";
            $objs[$contentObjId] = "{$contentObjId} 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream\nendobj\n";
        }
        $objs[2] = "2 0 obj\n<< /Type /Pages /Kids [" . implode(' ', $kids) . "] /Count {$pageCount} >>\nendobj\n";
        $objs[$fontObjId] = "{$fontObjId} 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n";
        ksort($objs);

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objs as $o) {
            $offsets[] = strlen($pdf);
            $pdf .= $o;
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objs); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }
}
