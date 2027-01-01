<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\EvaluationService;
use App\Domain\TrackerService;
use App\Domain\CycleService;
use App\Security\QrSvgRenderer;
use App\Security\Rbac;
use PDO;

/**
 * Controlled Print & Physical Printing Toolkit Controller:
 * - Official Evaluation Tool Print (/instrument/print)
 * - Physical Binder Printing Toolkit (/binder-kit/print)
 * - Per-Person / Program Tracker Print (/tracker/print)
 */
final class PrintToolkitController
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     * @return array{active: array<string, mixed>, cycles: list<array<string, mixed>>, can_manage: bool}
     */
    private function cycleContext(array $session, array $query = []): array
    {
        $svc = new CycleService($this->pdo);
        $qId = isset($query['cycle_id']) && (int) $query['cycle_id'] > 0 ? (int) $query['cycle_id'] : null;
        return [
            'active' => $svc->resolveActiveCycle($session, $qId),
            'cycles' => $svc->listCycles(),
            'can_manage' => Rbac::canManageCycles($session['roles'] ?? []),
        ];
    }

    /**
     * @param array<string, string> $opts
     */
    private function optList(array $opts, string $selected): string
    {
        $html = '';
        foreach ($opts as $val => $label) {
            $sel = $val === $selected ? ' selected' : '';
            $html .= '<option value="' . LayoutView::e($val) . '"' . $sel . '>' . LayoutView::e($label) . '</option>';
        }
        return $html;
    }

    public function renderPrintInstrument(array $session, string $programCode = 'BSCS', array $query = []): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $evalSvc = new EvaluationService($this->pdo);
        $allowedProgs = $evalSvc->listProgramsForCycle($activeCycle);
        $prog = in_array(strtoupper(trim($programCode)), $allowedProgs, true)
            ? strtoupper(trim($programCode))
            : ($allowedProgs[0] ?? 'BSCS');
        $progTitles = [
            'BSCS' => 'Bachelor of Science in Computer Science (BSCS)',
            'BSEMC' => 'Bachelor of Science in Entertainment and Multimedia Computing (BSEMC)',
            'BSIS' => 'Bachelor of Science in Information Systems (BSIS)',
            'BSOA' => 'Bachelor of Science in Office Administration (BSOA)',
            'BSNED' => 'Bachelor of Special Needs Education (BSNEd)',
            'BPA' => 'Bachelor of Public Administration (BPA)',
            'BSTM' => 'Bachelor of Science in Tourism Management (BSTM)',
        ];
        $progTitle = $progTitles[$prog] ?? $prog;

        $stage = strtoupper((string) ($activeCycle['stage'] ?? 'GP'));
        $stageLabel = match ($stage) {
            'GR' => 'GOVERNMENT RECOGNITION',
            'RENEWAL' => 'RENEWAL OF PERMIT',
            default => 'INITIAL PERMIT',
        };

        $engine = new \App\Domain\InstrumentEngineService($this->pdo);
        $rows = $engine->listCycleInstrumentRows($prog, $activeCycle);
        $ctx = $engine->listStreamlinedExportContext($prog, $activeCycle);
        $bySec = $ctx['by_section'];
        $findingsBySec = $ctx['findings_by_section'];

        $tree = $evalSvc->getProgramEvaluationTree($prog, false, $activeCycle);
        $overallPct = (float) ($tree['program_pct'] ?? 0);

        $progBtns = '';
        foreach ($allowedProgs as $p) {
            $cls = $p === $prog ? 'print-seg-tab is-active' : 'print-seg-tab';
            $progBtns .= '<a class="' . $cls . '" href="/instrument/print?program=' . $p . '">' . $p . '</a>';
        }

        $layoutControls = $this->renderPrintLayoutControls('folio', 'landscape', [
            ['attr' => 'data-print-toggle="links"', 'label' => 'Show Drive Links', 'checked' => true],
            ['attr' => 'data-print-toggle="status-tags"', 'label' => 'Show Status Tags', 'checked' => true],
            ['attr' => 'data-print-toggle="basis"', 'label' => 'Show CMO / Legal Basis', 'checked' => true],
            ['attr' => 'data-print-toggle="remarks"', 'label' => 'Show Findings &amp; Remarks', 'checked' => true],
            ['attr' => 'data-print-toggle="sigs"', 'label' => 'Show Signatories', 'checked' => true],
        ]);

        $toolbar = '<div class="print-toolbar">'
            . '<div class="print-toolbar-left">'
            . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . $prog . '">&larr; Back</a>'
            . '<div class="print-seg-tabs" role="tablist" aria-label="Program">' . $progBtns . '</div>'
            . '</div>'
            . '<div class="print-toolbar-right">'
            . $layoutControls
            . '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-print-page>Print / Save PDF</button>'
            . '</div></div>';

        $renderDocsHtml = static function (array $delivs, string $fallbackUrl): string {
            if ($delivs === [] && $fallbackUrl === '') {
                return '<span class="muted-sm">No documents linked yet.</span>';
            }
            $out = '<ul class="ched-doc-list">';
            foreach ($delivs as $d) {
                $code = LayoutView::e((string) ($d['doc_code'] ?: $d['item_code'] ?? ''));
                $title = LayoutView::e((string) ($d['required_artifact'] ?? ''));
                $url = trim((string) ($d['finalized_url'] ?: $d['for_review_url'] ?: ''));
                $status = LayoutView::e((string) ($d['v4_status'] ?? 'Not Started'));
                $out .= '<li><strong>' . $code . ':</strong> ' . $title . ' <span class="ched-status-tag">[' . $status . ']</span>'
                    . ($url !== '' ? '<div><a class="ched-drive-link" href="' . LayoutView::e($url) . '" target="_blank" rel="noopener">' . LayoutView::e($url) . '</a></div>' : '')
                    . '</li>';
            }
            if ($delivs === [] && $fallbackUrl !== '') {
                $out .= '<li><a class="ched-drive-link" href="' . LayoutView::e($fallbackUrl) . '" target="_blank" rel="noopener">' . LayoutView::e($fallbackUrl) . '</a></li>';
            }
            return $out . '</ul>';
        };

        $renderFindingsHtml = static function (array $findings): string {
            if ($findings === []) {
                return '';
            }
            $out = '<ul class="ched-doc-list">';
            foreach ($findings as $fn) {
                $out .= '<li><strong>[' . LayoutView::e((string) $fn['tag']) . ']</strong> ' . LayoutView::e((string) $fn['body']) . '</li>';
            }
            return $out . '</ul>';
        };

        $part1Rows = '';
        $part2Rows = '';
        $hasProgramMappings = !empty($ctx['deliverables']);
        foreach ($rows as $sec) {
            $secCode = strtoupper((string) ($sec['section_code'] ?? ''));
            if (str_starts_with($secCode, 'SB-')) {
                continue;
            }
            $sid = (int) ($sec['section_id'] ?? 0);
            $secDelivs = $bySec[$sid] ?? [];
            if ((string) ($sec['part_type'] ?? '') === 'PART_II') {
                if ($secCode === 'ADDITIONAL_MATH_REQUIREMENT' && $prog !== 'BSCS') {
                    continue;
                }
                if ($hasProgramMappings && $secDelivs === []) {
                    continue;
                }
            }
            $areaLbl = LayoutView::e(EvaluationService::officialAreaLabel((string) ($sec['section_code'] ?? '')));
            $minStd = '<strong>' . LayoutView::e((string) ($sec['title'] ?? '')) . '</strong>'
                . (!empty($sec['governing_basis']) ? '<div class="ched-basis">(' . LayoutView::e((string) $sec['governing_basis']) . ')</div>' : '');
            $docsHtml = $renderDocsHtml($secDelivs, (string) ($sec['drive_url'] ?? ''));
            $obsHtml = nl2br(LayoutView::e(trim((string) ($sec['evidence_notes'] ?? ''))));
            $recHtml = $renderFindingsHtml($findingsBySec[$sid] ?? []);

            $rawStatus = strtoupper((string) ($sec['display_status'] ?? $sec['effective_status'] ?? $sec['status'] ?? 'PENDING'));
            $secState = ($rawStatus === 'NOT_COMPLIED' || $rawStatus === 'NON_COMPLIANT') ? 'NOT_COMPLIED' : 'PENDING';
            if ($secState !== 'NOT_COMPLIED' && $secDelivs !== []) {
                $fin = 0;
                $act = 0;
                foreach ($secDelivs as $sd) {
                    $st = (string) ($sd['v4_status'] ?? 'Not Started');
                    if ($st === 'Finalized') {
                        $fin++;
                    } elseif ($st === 'Drafting' || $st === 'For Review') {
                        $act++;
                    }
                }
                if ($fin === count($secDelivs)) {
                    $secState = 'COMPLIED';
                } elseif ($fin > 0 || $act > 0) {
                    $secState = 'IN_PROGRESS';
                }
            } elseif ($rawStatus === 'COMPLIED') {
                $secState = 'COMPLIED';
            }

            if ((string) ($sec['part_type'] ?? '') === 'PART_I') {
                $stLbl = match ($secState) {
                    'COMPLIED' => 'Complied',
                    'NOT_COMPLIED' => 'Not Complied',
                    'IN_PROGRESS' => 'For Review / Drafting',
                    default => '',
                };
                $part1Rows .= '<tr>'
                    . '<td class="ched-area-col">' . $areaLbl . '</td>'
                    . '<td>' . $minStd . '</td>'
                    . '<td>' . $docsHtml . '</td>'
                    . '<td>' . $obsHtml . '</td>'
                    . '<td class="ched-status-col">' . $stLbl . '</td>'
                    . '<td class="ched-remarks-col">' . $recHtml . '</td>'
                    . '</tr>';
            } else {
                $part2Rows .= '<tr>'
                    . '<td class="ched-area-col">' . $areaLbl . '</td>'
                    . '<td>' . $minStd . '</td>'
                    . '<td>' . $docsHtml . '</td>'
                    . '<td>' . $obsHtml . '</td>'
                    . '<td class="ched-check-col">' . ($secState === 'COMPLIED' ? '&#10004;' : '') . '</td>'
                    . '<td class="ched-check-col">' . ($secState === 'NOT_COMPLIED' ? '&#10004;' : '') . '</td>'
                    . '<td class="ched-remarks-col">' . $recHtml . '</td>'
                    . '</tr>';
            }
        }

        $recSentence = $overallPct >= 100.0
            ? "Full compliance verified for {$progTitle}. Recommended for issuance of authority."
            : "The issuance of the {$stageLabel} for the {$progTitle} program is held in abeyance pending resolution of the noted deficiencies. The HEI is hereby advised to submit its compliance on or before January 28, 2027.";

        $cmoSubtitle = $prog === 'BSEMC'
            ? '(Based on the Policies, Standards and Guidelines of CMO 02, S. 2014 &amp; CMO 25, S. 2015)'
            : '(Based on the Policies, Standards and Guidelines of CMO 25, S. 2015)';
        $part2Header = $prog === 'BSEMC'
            ? 'PART II: PROGRAM (CMO NO. 02, S. 2014 &amp; CMO NO. 25, S. 2015)'
            : 'PART II: PROGRAM (CMO NO. 25, S. 2015)';
        $specLabel = $prog === 'BSEMC' ? 'Digital Animation Technology (DAT) / Game Development (GD)' : '';

        $sheet = '<div class="ched-print-wrap">'
            . $toolbar
            . $this->renderCyclePrintWatermark($activeCycle)
            . '<div class="print-stage">'
            . '<div class="ched-print-sheet is-paper-folio is-orient-landscape" id="ched-instrument-sheet" data-default-paper="folio" data-default-orientation="landscape">'
            . '<div class="ched-revised-line">Revised as of May 28, 2025</div>'
            . '<div class="ched-letterhead">'
            . '<img src="/assets/ched-logo.jpg" alt="CHED Seal" class="ched-seal-img">'
            . '<div class="ched-letterhead-center">'
            . '<div class="ched-comm-title">COMMISSION ON HIGHER EDUCATION</div>'
            . '<div class="ched-ncr-title">NATIONAL CAPITAL REGION</div>'
            . '</div>'
            . '<img src="/assets/bagong-pilipinas-logo.jpg" alt="Bagong Pilipinas" class="ched-bagong-img">'
            . '</div>'
            . '<div class="ched-doc-title-block">'
            . '<div>EVALUATION INSTRUMENT INFORMATION</div>'
            . '<div>TECHNOLOGY EDUCATION</div>'
            . '<div class="ched-doc-sub">' . $cmoSubtitle . '</div>'
            . '</div>'
            . '<table class="ched-meta-table"><tbody>'
            . '<tr><th>NAME OF HEI:</th><td>ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL AND COLLEGES, INC. (ACTS COLLEGES)</td><th>DATE APPLIED:</th><td>06/19/2026</td></tr>'
            . '<tr><th>ADDRESS:</th><td>CHICO STREET, NORTH SIGNAL VILLAGE, TAGUIG CITY</td><th>DATE OF EVALUATION / INSPECTION:</th><td>December 10, 2026</td></tr>'
            . '<tr><th>TYPE OF GOV\'T AUTHORITY BEING APPLIED FOR:</th><td>' . LayoutView::e($stageLabel) . '</td><th>PERSON IN-CHARGE:</th><td>MR. ROCLYN YAMSON / MS. VANESSA N. CAINDOY</td></tr>'
            . '<tr><th>EFFECTIVITY:</th><td>AY 2027-2028</td><th>CONTACT INFORMATION:</th><td>+63.924.461.2017</td></tr>'
            . '</tbody></table>'
            . '<table class="ched-meta-table ched-prog-table"><tbody>'
            . '<tr><th>PROGRAM:</th><td><strong>' . LayoutView::e($progTitle) . '</strong></td><th>SPECIALIZATION (if any):</th><td>' . LayoutView::e($specLabel) . '</td></tr>'
            . '</tbody></table>'
            . '<h1 class="sr-only">Official CHED Evaluation Tool — ' . LayoutView::e($prog) . '</h1>'
            . '<div class="ched-part-bar">PART I: GENERAL REQUIREMENTS</div>'
            . '<table class="ched-eval-table"><thead><tr>'
            . '<th>AREAS</th><th>MINIMUM REQUIREMENTS</th>'
            . '<th>DOCUMENTS REQUIRED<br><span class="ched-hdr-sub">(INSERT LINKS TO SUPPORTING DOCUMENTS)</span></th>'
            . '<th>OBSERVATIONS</th><th>COMPLIED OR<br>NOT COMPLIED</th><th class="ched-remarks-col">REMARKS / RECOMMENDATIONS / SUGGESTIONS</th>'
            . '</tr></thead><tbody>' . $part1Rows . '</tbody></table>'
            . '<div class="ched-part-bar mt-md">' . $part2Header . '</div>'
            . '<table class="ched-eval-table"><thead><tr>'
            . '<th>AREAS OF EVALUATION</th><th>MINIMUM STANDARDS</th>'
            . '<th>DOCUMENTS REQUIRED<br><span class="ched-hdr-sub">(INSERT LINKS TO SUPPORTING DOCUMENTS)</span></th>'
            . '<th>ANALYSIS OF ACTUAL SITUATION/OBSERVATION</th><th>COMPLIED</th><th>NOT COMPLIED</th><th class="ched-remarks-col">RECOMMENDATION / REMARKS</th>'
            . '</tr></thead><tbody>' . $part2Rows . '</tbody></table>';
        $evaluators = EvaluationService::programEvaluators($prog);
        $sheet .= '<div class="ched-rec-block"><strong>RECOMMENDATION:</strong> ' . LayoutView::e($recSentence) . '</div>'
            . '<div class="ched-sig-section"><div class="ched-sig-heading">Evaluated by:</div>'
            . '<div class="ched-sig-grid">'
            . '<div class="ched-sig-box"><div class="ched-sig-line">' . LayoutView::e($evaluators[0]) . '</div><div class="ched-sig-role">RQAT MEMBER</div></div>'
            . '<div class="ched-sig-box"><div class="ched-sig-line">' . LayoutView::e($evaluators[1]) . '</div><div class="ched-sig-role">RQAT MEMBER</div></div>'
            . '<div class="ched-sig-box"><div class="ched-sig-line">&nbsp;</div><div class="ched-sig-role">RQAT MEMBER</div></div>'
            . '<div class="ched-sig-box"><div class="ched-sig-line">MARIDEL T. NEGRADAS</div><div class="ched-sig-role">CHED NCR Education Supervisor II<br>Program In-charge</div></div>'
            . '</div>'
            . '<div class="ched-sig-heading mt-md">Conforme:</div>'
            . '<div class="ched-sig-grid">'
            . '<div class="ched-sig-box is-left"><div class="ched-sig-name-plain">MR. ROCLYN B. YAMSON</div><div class="ched-sig-role-left">Dean, Institute of Information and Communications Technology<br>Asian Christian Technological School and Colleges<br><strong>Date: Dec. 10, 2026</strong></div></div>'
            . '<div class="ched-sig-box is-left"><div class="ched-sig-name-plain">PASTOR JAYVIE G. VALENZUELA</div><div class="ched-sig-role-left">HR Department Head<br>Asian Christian Technological School and Colleges</div></div>'
            . '</div></div>'
            . '</div></div></div>';

        return LayoutView::render('Print / Preview Official Evaluation Tool — ' . $prog, $sheet, $session, $cycleCtx);
    }

    /**
     * Physical Printing Toolkit: Binder Covers, Master TOC, Per-Criterion Title & TOC Pages, Spine Labels, and Divider Tabs.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function renderBinderToolkit(array $session, array $query): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $eval = new EvaluationService($this->pdo);
        $allowedProgs = $eval->listProgramsForCycle($activeCycle);

        $prog = strtoupper(trim((string) ($query['program'] ?? ($allowedProgs[0] ?? 'BSCS'))));
        if (!in_array($prog, $allowedProgs, true)) {
            $prog = $allowedProgs[0] ?? 'BSCS';
        }
        $part = strtoupper(trim((string) ($query['part'] ?? 'PART_I')));
        if (!in_array($part, ['PART_I', 'PART_II'], true)) {
            $part = 'PART_I';
        }
        $binderFilter = strtolower(trim((string) ($query['binder_filter'] ?? 'all')));
        if (!in_array($binderFilter, ['all', 'missing', 'in_binder'], true)) {
            $binderFilter = 'all';
        }

        $tree = $eval->getProgramEvaluationTree($prog, false, $activeCycle);
        $delivsBySec = $tree['deliverables_by_section'] ?? [];
        $partData = $tree['parts'][$part] ?? ['label' => ($part === 'PART_I' ? 'Part I: General Requirements' : 'Part II: Program Requirements'), 'rows' => []];
        $partLabel = $part === 'PART_I' ? 'Part I: General Requirements' : 'Part II: Program Requirements';
        $volLabel = $part === 'PART_I' ? 'Binder Vol. I — Institutional & General Requirements' : 'Binder Vol. II — ' . $prog . ' Program Requirements';
        $progTitles = [
            'BSCS' => 'Bachelor of Science in Computer Science (BSCS)',
            'BSEMC' => 'Bachelor of Science in Entertainment and Multimedia Computing (BSEMC)',
            'BSIS' => 'Bachelor of Science in Information Systems (BSIS)',
            'BSOA' => 'Bachelor of Science in Office Administration (BSOA)',
            'BSNED' => 'Bachelor of Special Needs Education (BSNEd)',
            'BPA' => 'Bachelor of Public Administration (BPA)',
            'BSTM' => 'Bachelor of Science in Tourism Management (BSTM)',
        ];
        $progInstitutes = [
            'BSCS' => 'IICT',
            'BSEMC' => 'IICT',
            'BSIS' => 'IICT',
            'BSOA' => 'IMPS',
            'BSNED' => 'IMPS',
            'BPA' => 'IMPS',
            'BSTM' => 'IMPS',
        ];
        $progTitle = $progTitles[$prog] ?? $prog;
        $progInst = $progInstitutes[$prog] ?? 'IICT';
        $docCode = 'ACTS-RQAT-' . $prog . '-' . ($part === 'PART_I' ? 'PT1' : 'PT2') . '-001';
        $volHeading = $prog . ' ' . ($part === 'PART_I' ? 'VOLUME I' : 'VOLUME II');
        $partUpper = strtoupper($partLabel);
        $toolkitHeaderLine = $prog . ' PHYSICAL PRINTING TOOLKIT &mdash; ' . $partUpper;
        $cycleAy = (string) ($activeCycle['academic_year'] ?? 'AY 2027-2028');
        $cycleStage = strtoupper((string) ($activeCycle['stage'] ?? 'GP'));
        $cycleStageLbl = CycleService::stageLabel($cycleStage);
        $cycleRef = trim((string) ($activeCycle['ched_ref_no'] ?? '')) ?: 'CHED-NCR Ref. No. 2026-11-16684';
        $cycleGateLong = !empty($activeCycle['internal_gate_date']) ? date('F j, Y', strtotime((string) $activeCycle['internal_gate_date'])) : 'January 9, 2027';
        $cycleHardLong = !empty($activeCycle['ched_hard_stop_date']) ? date('F j, Y', strtotime((string) $activeCycle['ched_hard_stop_date'])) : 'January 27, 2027';

        $sections = [];
        $totalItems = 0;
        $inBinderCount = 0;
        $tabNum = 1;
        foreach ($partData['rows'] as $row) {
            $sid = (int) $row['section_id'];
            $allItems = $delivsBySec[$sid] ?? [];
            $secTotal = count($allItems);
            $secInBinder = count(array_filter($allItems, static fn (array $d): bool => !empty($d['in_binder'])));
            $totalItems += $secTotal;
            $inBinderCount += $secInBinder;

            $filtered = array_values(array_filter($allItems, static function (array $d) use ($binderFilter): bool {
                $ib = !empty($d['in_binder']);
                if ($binderFilter === 'missing') {
                    return !$ib;
                }
                if ($binderFilter === 'in_binder') {
                    return $ib;
                }
                return true;
            }));

            $sections[] = [
                'tab_num' => $tabNum++,
                'section_id' => $sid,
                'section_code' => (string) $row['section_code'],
                'area_label' => EvaluationService::officialAreaLabel((string) $row['section_code']),
                'title' => (string) $row['title'],
                'governing_basis' => (string) ($row['governing_basis'] ?? ''),
                'total_count' => $secTotal,
                'in_binder_count' => $secInBinder,
                'items' => $filtered,
            ];
        }

        $progBtns = '';
        foreach ($allowedProgs as $p) {
            $cls = $p === $prog ? 'print-seg-tab is-active' : 'print-seg-tab';
            $progBtns .= '<a class="' . $cls . '" href="/binder-kit/print?program=' . $p . '&amp;part=' . $part . '&amp;binder_filter=' . $binderFilter . '">' . $p . '</a>';
        }
        $partBtns = '';
        foreach (['PART_I' => 'Part I', 'PART_II' => 'Part II'] as $pk => $pLbl) {
            $cls = $pk === $part ? 'print-seg-tab is-active' : 'print-seg-tab';
            $partBtns .= '<a class="' . $cls . '" href="/binder-kit/print?program=' . $prog . '&amp;part=' . $pk . '&amp;binder_filter=' . $binderFilter . '">' . $pLbl . '</a>';
        }
        $filterOpts = '';
        foreach (['all' => 'All Exhibits', 'missing' => 'Missing Only', 'in_binder' => 'In Binder Only'] as $fk => $fLbl) {
            $sel = $fk === $binderFilter ? ' selected' : '';
            $url = '/binder-kit/print?program=' . $prog . '&part=' . $part . '&binder_filter=' . $fk;
            $filterOpts .= '<option value="' . LayoutView::e($url) . '"' . $sel . '>' . LayoutView::e($fLbl) . '</option>';
        }
        $filterSelect = '<select class="print-select" data-nav-select aria-label="Filter binder items">' . $filterOpts . '</select>';

        $layoutControls = $this->renderPrintLayoutControls('folio', 'portrait', [
            ['attr' => 'data-print-toggle="cover"', 'label' => 'Include Binder Cover', 'checked' => true],
            ['attr' => 'data-print-toggle="toc"', 'label' => 'Include Master Binder TOC', 'checked' => true],
            ['attr' => 'data-print-toggle="sections"', 'label' => 'Include Section Title &amp; TOC Pages', 'checked' => true],
            ['attr' => 'data-print-toggle="spines"', 'label' => 'Include Spine Labels (2&quot; &amp; 3&quot;)', 'checked' => true],
            ['attr' => 'data-print-toggle="tabs"', 'label' => 'Include Divider Tab Strips', 'checked' => true],
            ['attr' => 'data-print-toggle="desc"', 'label' => 'Show Descriptions', 'checked' => true],
            ['attr' => 'data-print-toggle="qr"', 'label' => 'Show QR Codes (Official Records)', 'checked' => true],
            ['attr' => 'data-print-toggle="links"', 'label' => 'Show Drive Links', 'checked' => false],
            ['attr' => 'data-print-toggle="in-binder"', 'label' => 'Show In Binder Column', 'checked' => true],
            ['attr' => 'data-print-toggle="status-tags"', 'label' => 'Show Status Column', 'checked' => true],
        ]);

        $toolbar = '<div class="print-toolbar">'
            . '<div class="print-toolbar-left">'
            . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . $prog . '">&larr; Back</a>'
            . '<div class="print-seg-tabs" role="tablist" aria-label="Program">' . $progBtns . '</div>'
            . '<div class="print-seg-tabs" role="tablist" aria-label="Binder Volume">' . $partBtns . '</div>'
            . '</div>'
            . '<div class="print-toolbar-right">'
            . $filterSelect
            . $layoutControls
            . '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-print-page>Print / Save PDF</button>'
            . '</div></div>';

        $chairStmt = $this->pdo->prepare(
            "SELECT officer_id, full_name, first_name, middle_name, last_name, honorific, credentials, institutional_title, committee_designation
             FROM officers
             WHERE is_active = 1 AND (institutional_title LIKE ? OR committee_designation LIKE ?)
             ORDER BY officer_id ASC LIMIT 1"
        );
        $chairLike = '%' . $prog . '%Chair%';
        $chairStmt->execute([$chairLike, $chairLike]);
        $chairRow = $chairStmt->fetch(PDO::FETCH_ASSOC) ?: ['officer_id' => 0, 'full_name' => 'Program Chair', 'institutional_title' => $prog . ' Program Chair', 'committee_designation' => ''];
        $chairOfficerId = (int) ($chairRow['officer_id'] ?? 0);
        $chairFormal = \App\Domain\RosterRepository::formatFormalName($chairRow);
        $chairDesig = trim((string) ($chairRow['committee_designation'] ?? ''));
        $chairRoleText = ($chairDesig !== '' && stripos($chairDesig, $prog) !== false)
            ? $chairDesig
            : (string) $chairRow['institutional_title'];
        $approvalTableHtml = $this->buildApprovalSignatoryTable($chairOfficerId, $chairFormal, $chairRoleText);

        $binderPct = $totalItems > 0 ? round(($inBinderCount / $totalItems) * 100, 1) : 0.0;
        $coverPage = '<section class="binder-cover-page">'
            . '<div class="binder-cover-top">'
            . '<img src="/assets/acts-seal.png" alt="ACTS Seal" class="binder-cover-seal">'
            . '<div class="binder-cover-inst">ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL &amp; COLLEGES, INC.</div>'
            . '<div class="binder-cover-motto">&ldquo;Educating Minds, Upgrading Skills, Building Character Lives for the Glory of God.&rdquo;</div>'
            . '<div class="binder-cover-archive">CHED-RQAT COMPLIANCE &amp; ACCREDITATION PHYSICAL EVIDENCE ARCHIVE</div>'
            . '</div>'
            . '<div class="binder-vol-banner">'
            . '<div class="binder-vol-code">' . LayoutView::e($volHeading) . '</div>'
            . '<h1 class="binder-vol-part">' . LayoutView::e($partUpper) . '</h1>'
            . '<div class="binder-vol-sub">' . LayoutView::e($progTitle) . ' &bull; ' . LayoutView::e($cycleAy . ' ' . $cycleStageLbl) . ' Filing</div>'
            . '</div>'
            . '<table class="ched-eval-table binder-kpi-table"><thead><tr>'
            . '<th>TOTAL SECTIONS</th><th>TOTAL EXHIBITS</th><th>IN BINDER</th><th>TARGET AUTHORITY</th>'
            . '</tr></thead><tbody><tr>'
            . '<td class="binder-center"><strong>' . count($sections) . '</strong></td>'
            . '<td class="binder-center"><strong>' . $totalItems . '</strong></td>'
            . '<td class="binder-center"><strong>' . $inBinderCount . ' / ' . $totalItems . ' (' . $binderPct . '%)</strong></td>'
            . '<td class="binder-center"><strong>' . LayoutView::e($cycleAy . ' ' . $cycleStage) . '</strong></td>'
            . '</tr></tbody></table>'
            . '<div class="binder-ctrl-notice"><strong>Document Control Notice:</strong> Document Code: ' . LayoutView::e($docCode)
            . ' &nbsp;|&nbsp; Rev. 00 &nbsp;|&nbsp; CONTROLLED COPY &nbsp;|&nbsp; ' . LayoutView::e($cycleRef) . ' &nbsp;|&nbsp; Internal Gate: ' . LayoutView::e($cycleGateLong) . ' &nbsp;|&nbsp; CHED Hard-Stop: ' . LayoutView::e($cycleHardLong) . '</div>'
            . '<div class="binder-rev-heading">Document Approval &amp; Revision History (Initial Release)</div>'
            . $approvalTableHtml
            . '<table class="ched-eval-table binder-rev-table"><thead><tr>'
            . '<th>Rev. No.</th><th>Effective Date</th><th>Section</th><th>Summary of Change</th><th>Reason / Trigger</th><th>Approved By</th>'
            . '</tr></thead><tbody><tr>'
            . '<td class="binder-center"><strong>Rev. 00</strong></td>'
            . '<td class="binder-center">2027-01-01</td>'
            . '<td class="binder-center">All Tabs</td>'
            . '<td>Initial controlled release of ' . LayoutView::e($volHeading) . ' (' . LayoutView::e($partLabel) . ') Physical Printing Toolkit with standardized ACTS branding, Folio Portrait setup, clean tables, and verified doc codes.</td>'
            . '<td class="binder-center">CHED-NCR GP Filing Readiness</td>'
            . '<td class="binder-center">College President</td>'
            . '</tr></tbody></table>'
            . '</section>';

        $masterMax = ['tab' => 4, 'code' => 12, 'title' => 24, 'filed' => 5, 'in_binder' => 9];
        $secMax = ['num' => 2, 'in_binder' => 9, 'code' => 10, 'req' => 45, 'pic' => 8, 'status' => 6, 'qr' => 9];
        foreach ($sections as $sec) {
            $masterMax['tab'] = max($masterMax['tab'], strlen('Tab ' . $sec['tab_num']));
            $masterMax['code'] = max($masterMax['code'], strlen((string) $sec['section_code']));
            $masterMax['title'] = max($masterMax['title'], strlen((string) $sec['area_label'] . ' — ' . (string) $sec['title']));
            $masterMax['filed'] = max($masterMax['filed'], strlen($sec['in_binder_count'] . ' / ' . $sec['total_count']));
            $secMax['num'] = max($secMax['num'], strlen((string) count($sec['items'])));
            foreach ($sec['items'] as $item) {
                $c = (string) ($item['doc_code'] ?: $item['item_code'] ?? '');
                $t = (string) ($item['required_artifact'] ?? '');
                $d = trim((string) ($item['requirement_description'] ?? ''));
                $p = (string) ($item['lead_name'] ?? '');
                $s = (string) ($item['v4_status'] ?? 'Not Started');
                $secMax['code'] = max($secMax['code'], strlen($c));
                $secMax['req'] = max($secMax['req'], strlen($t) + ($d !== '' ? (int) ceil(strlen($d) * 0.5) : 0));
                $secMax['pic'] = max($secMax['pic'], strlen($p));
                $secMax['status'] = max($secMax['status'], strlen($s));
            }
        }
        $masterW = $this->computeBinderColumnWidths([
            'tab' => ['chars' => $masterMax['tab'], 'min' => 6.5, 'max' => 8.5],
            'code' => ['chars' => $masterMax['code'], 'min' => 20.0, 'max' => 27.0],
            'title' => ['chars' => $masterMax['title'], 'min' => 48.0, 'max' => 62.0],
            'filed' => ['chars' => $masterMax['filed'], 'min' => 7.0, 'max' => 9.0],
            'in_binder' => ['chars' => $masterMax['in_binder'], 'min' => 7.5, 'max' => 9.5],
        ], 'title');
        $secW = $this->computeBinderColumnWidths([
            'num' => ['chars' => $secMax['num'], 'min' => 3.5, 'max' => 4.5],
            'in_binder' => ['chars' => $secMax['in_binder'], 'min' => 7.5, 'max' => 9.5],
            'code' => ['chars' => $secMax['code'], 'min' => 11.5, 'max' => 14.5],
            'req' => ['chars' => $secMax['req'], 'min' => 42.0, 'max' => 58.0],
            'pic' => ['chars' => $secMax['pic'], 'min' => 13.0, 'max' => 16.0],
            'status' => ['chars' => $secMax['status'], 'min' => 7.5, 'max' => 10.0],
            'qr' => ['chars' => $secMax['qr'], 'min' => 7.5, 'max' => 9.5],
        ], 'req');

        $masterRows = '';
        foreach ($sections as $sec) {
            $allFiled = $sec['total_count'] > 0 && $sec['in_binder_count'] >= $sec['total_count'];
            $boxMark = $allFiled ? '<span class="binder-pill-ok">&#9745; YES</span>' : '<span class="binder-chk-inline">&#9744; YES &nbsp; &#9744; NO</span>';
            $masterRows .= '<tr>'
                . '<td class="binder-center"><strong>Tab ' . $sec['tab_num'] . '</strong></td>'
                . '<td class="binder-center"><span class="mono-code">' . LayoutView::e($sec['section_code']) . '</span></td>'
                . '<td><strong>' . LayoutView::e($sec['area_label']) . '</strong> &mdash; ' . LayoutView::e($sec['title']) . '</td>'
                . '<td class="binder-center"><strong>' . $sec['in_binder_count'] . ' / ' . $sec['total_count'] . '</strong></td>'
                . '<td class="binder-center binder-check-cell binder-inbinder-col">' . $boxMark . '</td>'
                . '</tr>';
        }
        $docHeaderHtml = '<table class="binder-ctrl-hdr"><tbody><tr>'
            . '<td class="binder-ctrl-logo"><img src="/assets/acts-seal.png" alt="ACTS Seal"></td>'
            . '<td class="binder-ctrl-brand">'
            . '<div class="binder-ctrl-inst">ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL &amp; COLLEGES, INC.</div>'
            . '<div class="binder-ctrl-motto">&ldquo;Educating Minds, Building Character Lives for the Glory of God.&rdquo;</div>'
            . '<div class="binder-ctrl-sub">' . $toolkitHeaderLine . '</div>'
            . '</td>'
            . '<td class="binder-ctrl-meta-cell">'
            . '<table class="binder-ctrl-meta"><tbody>'
            . '<tr><th>Document Code:</th><td>' . LayoutView::e($docCode) . '</td></tr>'
            . '<tr><th>Rev. No. / Status:</th><td>Rev. 00 &nbsp;|&nbsp; CONTROLLED COPY</td></tr>'
            . '<tr><th>Effective Date:</th><td>January 1, 2027</td></tr>'
            . '</tbody></table>'
            . '</td>'
            . '</tr></tbody></table>';

        $docFooterHtml = '<div class="binder-ctrl-ftr">'
            . '<div class="binder-ctrl-ftr-left">'
            . '<div><strong>CONTROLLED COPY</strong> &nbsp;|&nbsp; Review Cycle: Annual / upon CHED issuance &nbsp;|&nbsp; Printed copies are UNCONTROLLED unless stamped. Superseded copies: OBSOLETE.</div>'
            . '<div>Main: 503 Eagle St., Brgy. Pinagsama, Taguig City &nbsp;|&nbsp; Annex: Chico St., North Signal Village, Taguig City &nbsp;|&nbsp; www.actscolleges.edu.ph</div>'
            . '</div>'
            . '<div class="binder-ctrl-ftr-right">'
            . '<div>CHED-NCR Ref. No. 2026-11-16684</div>'
            . '<div>AY 2027&ndash;2028 GP Filing</div>'
            . '</div></div>';

        $wrapCtrlChrome = static fn (string $innerHtml): string => '<table class="binder-print-shell">'
            . '<thead><tr><td>' . $docHeaderHtml . '</td></tr></thead>'
            . '<tfoot><tr><td>' . $docFooterHtml . '</td></tr></tfoot>'
            . '<tbody><tr><td>' . $innerHtml . '</td></tr></tbody>'
            . '</table>';

        $masterTocPage = '<section class="binder-master-toc-page binder-page-break">'
            . $wrapCtrlChrome(
                '<div class="binder-toc-sub">' . LayoutView::e($prog . ' — ' . $partLabel) . '</div>'
                . '<h2 class="binder-toc-heading">Master Binder Table of Contents</h2>'
                . '<p class="binder-toc-note">Check each section off after verifying that all printed documentary exhibits and administrative proofs are physically filed behind the corresponding numbered divider tab.</p>'
                . '<table class="ched-eval-table binder-table mt-sm"><thead><tr>'
                . '<th class="binder-center" data-base-width="' . $masterW['tab'] . '">Tab</th>'
                . '<th class="binder-center" data-base-width="' . $masterW['code'] . '">Section Code</th>'
                . '<th data-binder-primary-col="1" data-base-width="' . $masterW['title'] . '">Part / Area Criterion</th>'
                . '<th class="binder-center" data-base-width="' . $masterW['filed'] . '">Filed</th>'
                . '<th class="binder-center binder-inbinder-col" data-base-width="' . $masterW['in_binder'] . '">In Binder</th>'
                . '</tr></thead><tbody>' . $masterRows . '</tbody></table>'
            )
            . '</section>';

        $sectionPages = '';
        $tabPairs = array_chunk($sections, 2);
        $tabStripRows = '';
        foreach ($tabPairs as $pair) {
            $left = $pair[0];
            $right = $pair[1] ?? null;
            $leftHtml = '<div class="binder-strip-top">TAB ' . $left['tab_num'] . ' &nbsp;|&nbsp; ' . LayoutView::e($prog) . '</div>'
                . '<div class="binder-strip-name">' . LayoutView::e($left['area_label']) . '</div>'
                . '<div class="binder-strip-code">' . LayoutView::e($left['section_code']) . '</div>';
            $rightHtml = $right !== null
                ? '<div class="binder-strip-top">TAB ' . $right['tab_num'] . ' &nbsp;|&nbsp; ' . LayoutView::e($prog) . '</div>'
                . '<div class="binder-strip-name">' . LayoutView::e($right['area_label']) . '</div>'
                . '<div class="binder-strip-code">' . LayoutView::e($right['section_code']) . '</div>'
                : '&mdash;';
            $tabStripRows .= '<tr><td class="binder-center">' . $leftHtml . '</td><td class="binder-center">' . $rightHtml . '</td></tr>';
        }
        foreach ($sections as $sec) {

            if ($binderFilter !== 'all' && $sec['items'] === []) {
                continue;
            }
            $itemRows = '';
            $seq = 1;
            foreach ($sec['items'] as $item) {
                $ib = !empty($item['in_binder']);
                $chkGlyph = $ib
                    ? '<span class="binder-pill-ok">&#9745; YES</span>'
                    : '<div class="binder-chk-stack"><span>&#9744; YES</span><span>&#9744; NO</span></div>';
                $code = LayoutView::e((string) ($item['doc_code'] ?: $item['item_code'] ?? ''));
                $title = LayoutView::e((string) ($item['required_artifact'] ?? ''));
                $desc = trim((string) ($item['requirement_description'] ?? ''));
                $url = trim((string) ($item['finalized_url'] ?: $item['for_review_url'] ?: ''));
                $status = LayoutView::e((string) ($item['v4_status'] ?? 'Not Started'));
                $pic = LayoutView::e((string) ($item['lead_name'] ?? ''));
                $qrHtml = '<span class="muted-sm">&mdash;</span>';
                if ($url !== '') {
                    $qrPayload = (string) preg_replace('/[?&]usp=[^&]+$/', '', $url);
                    try {
                        $qrHtml = '<div class="binder-qr-wrap" title="' . LayoutView::e($url) . '">'
                            . QrSvgRenderer::render($qrPayload, 2, 2, 'Official Record QR Code')
                            . '</div>';
                    } catch (\Throwable) {
                        $qrHtml = '<a class="ched-drive-link" href="' . LayoutView::e($url) . '" target="_blank" rel="noopener">Open</a>';
                    }
                }
                $itemRows .= '<tr>'
                    . '<td class="binder-center"><strong>' . $seq++ . '</strong></td>'
                    . '<td class="binder-center binder-check-cell binder-inbinder-col">' . $chkGlyph . '</td>'
                    . '<td class="binder-center"><span class="mono-code">' . $code . '</span></td>'
                    . '<td><div class="binder-req-title">' . $title . '</div>'
                    . ($desc !== '' ? '<div class="pchk-req-desc">' . LayoutView::e($desc) . '</div>' : '')
                    . ($url !== '' ? '<div><a class="ched-drive-link" href="' . LayoutView::e($url) . '" target="_blank" rel="noopener">' . LayoutView::e($url) . '</a></div>' : '')
                    . '</td>'
                    . '<td class="binder-center">' . $pic . '</td>'
                    . '<td class="binder-center ched-status-tag">' . $status . '</td>'
                    . '<td class="binder-center binder-qr-col">' . $qrHtml . '</td>'
                    . '</tr>';
            }
            if ($itemRows === '') {
                $itemRows = '<tr><td colspan="7" class="binder-center muted-sm">No requirements mapped to this criterion yet.</td></tr>';
            }

            $sectionPages .= '<section class="binder-section-title-page binder-page-break">'
                . '<div class="binder-divider-kicker">CHED-RQAT PHYSICAL BINDER DIVIDER</div>'
                . '<div class="binder-divider-center">'
                . '<img src="/assets/acts-seal.png" alt="ACTS Seal" class="binder-divider-seal">'
                . '<div class="binder-divider-tab">SECTION TAB ' . $sec['tab_num'] . '</div>'
                . '<h2 class="binder-sec-cover-title">' . LayoutView::e($sec['area_label']) . '</h2>'
                . '<div class="binder-divider-crit">' . LayoutView::e($sec['title']) . '</div>'
                . ($sec['governing_basis'] !== '' ? '<div class="binder-divider-basis">Governing Basis: ' . LayoutView::e($sec['governing_basis']) . '</div>' : '')
                . '<table class="ched-eval-table binder-divider-table"><thead><tr>'
                . '<th>SECTION CODE</th><th>TOTAL EXHIBITS</th><th>IN BINDER</th>'
                . '</tr></thead><tbody><tr>'
                . '<td class="binder-center"><strong>' . LayoutView::e($sec['section_code']) . '</strong></td>'
                . '<td class="binder-center">' . $sec['total_count'] . '</td>'
                . '<td class="binder-center">' . $sec['in_binder_count'] . ' / ' . $sec['total_count'] . '</td>'
                . '</tr></tbody></table>'
                . '<div class="binder-divider-foot">Program: ' . LayoutView::e($progTitle) . ' &nbsp;|&nbsp; Section: Tab ' . $sec['tab_num'] . ' (' . LayoutView::e($sec['section_code']) . ')</div>'
                . '</div></section>'
                . '<section class="binder-section-page binder-page-break">'
                . $wrapCtrlChrome(
                    '<h2 class="binder-sec-bar-title">TAB ' . $sec['tab_num'] . ' &nbsp;|&nbsp; ' . LayoutView::e($sec['area_label']) . '</h2>'
                    . '<div class="binder-sec-subline"><strong>Section Table of Contents &mdash; Section Criterion:</strong> ' . LayoutView::e($sec['title'])
                    . ($sec['governing_basis'] !== '' ? ' &nbsp;|&nbsp; <strong>Governing Basis:</strong> ' . LayoutView::e($sec['governing_basis']) : '') . '</div>'
                    . '<div class="binder-sec-subline"><strong>Section Code:</strong> ' . LayoutView::e($sec['section_code'])
                    . ' &nbsp;|&nbsp; <strong>Physical Filing Status:</strong> ' . $sec['in_binder_count'] . ' / ' . $sec['total_count'] . ' In Binder</div>'
                    . '<table class="ched-eval-table binder-table mt-sm"><thead><tr>'
                    . '<th class="binder-center" data-base-width="' . $secW['num'] . '">#</th>'
                    . '<th class="binder-center binder-inbinder-col" data-base-width="' . $secW['in_binder'] . '">In Binder</th>'
                    . '<th class="binder-center" data-base-width="' . $secW['code'] . '">Doc / Task Code</th>'
                    . '<th data-binder-primary-col="1" data-base-width="' . $secW['req'] . '">Requirement / Exhibit &amp; Description</th>'
                    . '<th class="binder-center" data-base-width="' . $secW['pic'] . '">Lead PIC</th>'
                    . '<th class="binder-center ched-status-tag" data-base-width="' . $secW['status'] . '">Status</th>'
                    . '<th class="binder-center binder-qr-col" data-base-width="' . $secW['qr'] . '">QR</th>'
                    . '</tr></thead><tbody>' . $itemRows . '</tbody></table>'
                )
                . '</section>';
        }

        $spinesAndTabsPage = '<div class="binder-spines-tabs-page binder-page-break">'
            . $wrapCtrlChrome(
                '<section class="binder-spines-page">'
                . '<h2 class="binder-toc-heading">Binder Spine Labels (2-Inch &amp; 3-Inch Cut-Outs)</h2>'
                . '<p class="binder-toc-note">Print and trim along the dashed border to insert into the clear spine pocket of your 2-inch or 3-inch ring binder.</p>'
                . '<div class="binder-spines-frame">'
                . '<div class="binder-spine-box is-2in">'
                . '<img src="/assets/acts-seal.png" alt="ACTS Seal" class="binder-spine-seal">'
                . '<div class="binder-spine-prog">' . LayoutView::e($prog) . '</div>'
                . '<div class="binder-spine-part">' . LayoutView::e($part === 'PART_I' ? 'PART I: GENERAL' : 'PART II: PROGRAM') . '</div>'
                . '<div class="binder-spine-sub">CHED-RQAT Archive<br>2&quot; Spine &bull; AY 2027&ndash;2028</div>'
                . '</div>'
                . '<div class="binder-spine-box is-3in">'
                . '<img src="/assets/acts-seal.png" alt="ACTS Seal" class="binder-spine-seal">'
                . '<div class="binder-spine-prog">' . LayoutView::e($prog) . '</div>'
                . '<div class="binder-spine-part">' . LayoutView::e($partLabel) . '</div>'
                . '<div class="binder-spine-sub">CHED-RQAT Archive<br>3&quot; Spine &bull; AY 2027&ndash;2028</div>'
                . '</div>'
                . '</div></section>'
                . '<section class="binder-tabs-page">'
                . '<h2 class="binder-toc-heading">Divider Tab Strips (Printable Tab Titles)</h2>'
                . '<p class="binder-toc-note">Cut along the borders and insert into standard plastic divider tabs in order (Tab 1 to Tab ' . count($sections) . ').</p>'
                . '<table class="ched-eval-table binder-table binder-strip-table"><thead><tr>'
                . '<th class="binder-center binder-half-col">Left Tab Strip</th><th class="binder-center binder-half-col">Right Tab Strip</th>'
                . '</tr></thead><tbody>' . $tabStripRows . '</tbody></table>'
                . '<div class="binder-timeline-note"><strong>Timeline Reminder:</strong> Asian Christian Technological School &amp; Colleges, Inc. (Est. 2008) &nbsp;|&nbsp; ' . LayoutView::e($cycleRef) . ' &nbsp;|&nbsp; Internal Gate: ' . LayoutView::e($cycleGateLong) . ' &nbsp;|&nbsp; CHED Hard-Stop: ' . LayoutView::e($cycleHardLong) . '</div>'
                . '</section>'
            )
            . '</div>';

        $sheet = '<div class="ched-print-wrap">'
            . $toolbar
            . $this->renderCyclePrintWatermark($activeCycle)
            . '<div class="print-stage">'
            . '<div class="ched-print-sheet binder-kit-sheet is-paper-folio is-orient-portrait is-links-hidden" id="binder-kit-sheet" data-default-paper="folio" data-default-orientation="portrait">'
            . $coverPage
            . $masterTocPage
            . $sectionPages
            . $spinesAndTabsPage
            . '</div></div></div>';

        return LayoutView::render('Physical Printing Toolkit — ' . $prog . ' (' . $part . ')', $sheet, $session, $cycleCtx);
    }

    /**
     * Computes uniform, data-driven percentage column widths summing to 100.0%.
     *
     * @param array<string, array{chars: int, min: float, max: float}> $specs
     * @return array<string, float>
     */
    private function computeBinderColumnWidths(array $specs, string $primaryKey): array
    {
        $totalChars = 0;
        foreach ($specs as $s) {
            $totalChars += max(1, (int) $s['chars']);
        }
        $widths = [];
        foreach ($specs as $k => $s) {
            $raw = (max(1, (int) $s['chars']) / max(1, $totalChars)) * 100.0;
            $widths[$k] = max((float) $s['min'], min((float) $s['max'], $raw));
        }
        for ($iter = 0; $iter < 6; $iter++) {
            $diff = 100.0 - array_sum($widths);
            if (abs($diff) < 0.05) {
                break;
            }
            $flexKeys = [];
            foreach ($specs as $k => $s) {
                if (($diff > 0 && $widths[$k] < $s['max'] - 0.01) || ($diff < 0 && $widths[$k] > $s['min'] + 0.01)) {
                    $flexKeys[] = $k;
                }
            }
            if ($flexKeys === []) {
                break;
            }
            $flexSum = 0.0;
            foreach ($flexKeys as $k) {
                $flexSum += $widths[$k];
            }
            foreach ($flexKeys as $k) {
                $share = $flexSum > 0 ? ($widths[$k] / $flexSum) : (1.0 / count($flexKeys));
                $widths[$k] = max((float) $specs[$k]['min'], min((float) $specs[$k]['max'], $widths[$k] + $diff * $share));
            }
        }
        foreach ($widths as $k => $w) {
            $widths[$k] = round($w, 1);
        }
        if (isset($widths[$primaryKey])) {
            $widths[$primaryKey] = round($widths[$primaryKey] + (100.0 - array_sum($widths)), 1);
        }
        return $widths;
    }

    /**
     * Builds the Document Approval / Role-Based Verification table with anti-self-review filtering:
     * excludes the Submitter from Verified By, and falls back to Co-Chair for Approved By if Submitter is Chair.
     */
    private function buildApprovalSignatoryTable(int $submitterOfficerId, string $submitterFormalName, string $submitterRoleTitle): string
    {
        $approverStmt = $this->pdo->prepare(
            "SELECT o.officer_id, o.full_name, o.first_name, o.middle_name, o.last_name,
                    o.honorific, o.credentials, o.institutional_title, o.committee_designation, r.role_code
             FROM officers o
             INNER JOIN officer_roles r ON r.officer_id = o.officer_id
             WHERE o.is_active = 1 AND r.role_code = 'CHAIRPERSON' AND o.officer_id <> ?
             ORDER BY o.officer_id ASC LIMIT 1"
        );
        $approverStmt->execute([$submitterOfficerId]);
        $approverRow = $approverStmt->fetch(PDO::FETCH_ASSOC);
        if (!$approverRow) {
            $coChairStmt = $this->pdo->prepare(
                "SELECT o.officer_id, o.full_name, o.first_name, o.middle_name, o.last_name,
                        o.honorific, o.credentials, o.institutional_title, o.committee_designation, r.role_code
                 FROM officers o
                 INNER JOIN officer_roles r ON r.officer_id = o.officer_id
                 WHERE o.is_active = 1 AND r.role_code = 'CO_CHAIR_DEAN' AND o.officer_id <> ?
                 ORDER BY o.officer_id ASC LIMIT 1"
            );
            $coChairStmt->execute([$submitterOfficerId]);
            $approverRow = $coChairStmt->fetch(PDO::FETCH_ASSOC) ?: [
                'officer_id' => 0,
                'full_name' => 'Co-Chair, RQAT Compliance Steering Committee',
                'institutional_title' => 'Office of the Dean / Institutional QA',
                'committee_designation' => 'Co-Chair, RQAT Compliance Steering Committee',
                'role_code' => 'CO_CHAIR_DEAN',
            ];
        }
        $approverOfficerId = (int) ($approverRow['officer_id'] ?? 0);
        $approverFormal = \App\Domain\RosterRepository::formatFormalName($approverRow);
        $approverRole = trim((string) ($approverRow['committee_designation'] ?? '')) !== ''
            ? (string) $approverRow['committee_designation']
            : ((string) ($approverRow['role_code'] ?? '') === 'CO_CHAIR_DEAN'
                ? 'Co-Chair, RQAT Compliance Steering Committee'
                : 'Chair, RQAT Compliance Steering Committee');

        $verifiers = $this->pdo->query(
            "SELECT DISTINCT o.officer_id, o.full_name, o.first_name, o.middle_name, o.last_name,
                    o.honorific, o.credentials, o.institutional_title, o.committee_designation, r.role_code
             FROM officers o
             INNER JOIN officer_roles r ON r.officer_id = o.officer_id
             WHERE o.is_active = 1 AND r.role_code IN ('CO_CHAIR_DEAN', 'SECRETARIAT')
             ORDER BY FIELD(r.role_code, 'CO_CHAIR_DEAN', 'SECRETARIAT'), o.officer_id ASC"
        )->fetchAll(PDO::FETCH_ASSOC);

        $verifierHtml = '';
        $seenVerifiers = [];
        foreach ($verifiers as $v) {
            $vid = (int) $v['officer_id'];
            if ($vid === $submitterOfficerId || $vid === $approverOfficerId || isset($seenVerifiers[$vid])) {
                continue;
            }
            $seenVerifiers[$vid] = true;
            $vRole = trim((string) ($v['committee_designation'] ?? '')) !== ''
                ? (string) $v['committee_designation']
                : ((string) $v['role_code'] === 'CO_CHAIR_DEAN'
                    ? 'Vice-Chair, RQAT Compliance Steering Committee'
                    : 'Secretariat, RQAT Compliance Steering Committee');
            $verifierHtml .= '<div class="binder-role-entry">'
                . '<div class="binder-role-name">' . LayoutView::e(\App\Domain\RosterRepository::formatFormalName($v)) . '</div>'
                . '<div class="binder-role-title">' . LayoutView::e($vRole) . '</div>'
                . '</div>';
        }
        $conflictNotice = '';
        if ($approverOfficerId === 0 || $verifierHtml === '') {
            $conflictNotice = '<div class="alert alert-warn" role="alert">Signatory Conflict Notice: Assign an independent active Steering Committee reviewer/approver to satisfy dual-hat separation.</div>';
        }
        if ($verifierHtml === '') {
            $verifierHtml = '<div class="binder-role-entry"><div class="binder-role-name">RQAT STEERING COMMITTEE</div><div class="binder-role-title">Independent QA &amp; Document Control Verification</div></div>';
        }

        return $conflictNotice . '<table class="ched-eval-table binder-approval-table"><thead><tr>'
            . '<th class="binder-left binder-sig-action">Action</th>'
            . '<th class="binder-left binder-sig-role">Accountable Institutional Role</th>'
            . '<th class="binder-center binder-sig-sign">Signature</th>'
            . '<th class="binder-center binder-sig-date">Date Signed</th>'
            . '</tr></thead><tbody>'
            . '<tr>'
            . '<td class="binder-left binder-vcenter"><strong>Submitted By</strong></td>'
            . '<td class="binder-left"><div class="binder-role-name">' . LayoutView::e(strtoupper($submitterFormalName)) . '</div><div class="binder-role-title">' . LayoutView::e($submitterRoleTitle) . '</div></td>'
            . '<td></td><td></td>'
            . '</tr>'
            . '<tr class="binder-row-alt">'
            . '<td class="binder-left binder-vcenter"><strong>Verified By</strong></td>'
            . '<td class="binder-left">' . $verifierHtml . '</td>'
            . '<td></td><td></td>'
            . '</tr>'
            . '<tr>'
            . '<td class="binder-left binder-vcenter"><strong>Approved By</strong></td>'
            . '<td class="binder-left"><div class="binder-role-name">' . LayoutView::e(strtoupper($approverFormal)) . '</div><div class="binder-role-title">' . LayoutView::e($approverRole) . '<br>' . LayoutView::e((string) ($approverRow['institutional_title'] ?? '')) . '</div></td>'
            . '<td></td><td></td>'
            . '</tr>'
            . '</tbody></table>';
    }

    /**
     * Printable Per-Person Compliance Directive & Granular Checklist (ACTS-RQAT-FM-001).
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    private function renderCyclePrintWatermark(array $cycle): string
    {
        $status = strtoupper((string) ($cycle['cycle_status'] ?? 'ACTIVE'));
        if ($status === 'ACTIVE') {
            return '';
        }
        $cls = $status === 'ARCHIVED' ? 'print-cycle-watermark is-archived' : 'print-cycle-watermark is-locked';
        return '<div class="' . $cls . '" aria-label="Read-Only Cycle Watermark">'
            . LayoutView::e($status . ' — READ-ONLY RECORD (' . (string) ($cycle['academic_year'] ?? '') . ' · ' . CycleService::stageLabel((string) ($cycle['stage'] ?? 'GP')) . ')')
            . '</div>';
    }

    public function renderPrintTracker(array $session, array $query): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $svc = new TrackerService($this->pdo);
        $data = $svc->listForTracker((int) $session['officer_id'], $session['roles'] ?? [], $query, $activeCycle);

        $backParams = array_filter([
            'officer_id' => $data['active_officer_filter'] !== '' ? (string) $data['active_officer_filter'] : null,
            'program' => trim((string) ($query['program'] ?? '')) ?: null,
            'task_type' => trim((string) ($query['task_type'] ?? '')) ?: null,
            'status' => trim((string) ($query['status'] ?? '')) ?: null,
            'q' => trim((string) ($query['q'] ?? '')) ?: null,
        ], static fn ($v): bool => $v !== null);
        $backHref = '/tracker' . ($backParams !== [] ? '?' . http_build_query($backParams) : '');

        $targetOfficer = $data['target_officer'] ?? null;
        $submitterId = $targetOfficer !== null ? (int) $targetOfficer['officer_id'] : 0;
        $picName = $targetOfficer !== null
            ? \App\Domain\RosterRepository::formatFormalName($targetOfficer)
            : 'All Assigned Persons-In-Charge (PICs)';
        $picTitle = $targetOfficer !== null ? (string) ($targetOfficer['institutional_title'] ?: 'Assigned Person-In-Charge') : 'Consolidated Institutional Compliance Roster';
        $pchkApprovalTable = $this->buildApprovalSignatoryTable($submitterId, $picName, $picTitle);
        $refSuffix = $targetOfficer !== null ? str_pad((string) $targetOfficer['officer_id'], 3, '0', STR_PAD_LEFT) : 'ALL';
        $refCode = 'ACTS-2026-RQAT-CHK-' . $refSuffix;

        $curProg = strtoupper(trim((string) ($query['program'] ?? '')));
        $curStat = trim((string) ($query['status'] ?? ''));
        $curType = strtoupper(trim((string) ($query['task_type'] ?? '')));
        $scopeLabel = $curProg !== '' ? $curProg : 'BSCS, BSIS, BSEMC';
        $sc = $data['status_counts'] ?? ['Not Started' => 0, 'Drafting' => 0, 'For Review' => 0, 'Finalized' => 0];
        $total = (int) ($data['total'] ?? 0);
        $earned = number_format((float) ($data['earned_points'] ?? 0.0), 2);
        $pct = (float) ($data['pct'] ?? 0.0);

        $officerFilterHtml = '';
        if ($data['is_steering']) {
            $selAll = $data['active_officer_filter'] === 'ALL' ? ' selected' : '';
            $officerFilterHtml .= '<label class="print-filter-lbl"><span>PIC</span><select name="officer_id" aria-label="Filter Person"><option value="ALL"' . $selAll . '>All PICs</option>';
            foreach ($data['officers'] as $o) {
                $oid = (string) $o['officer_id'];
                $sel = $data['active_officer_filter'] === $oid ? ' selected' : '';
                $officerFilterHtml .= '<option value="' . $oid . '"' . $sel . '>' . LayoutView::e((string) $o['full_name']) . '</option>';
            }
            $officerFilterHtml .= '</select></label>';
        } else {
            $officerFilterHtml .= '<input type="hidden" name="officer_id" value="' . LayoutView::e((string) $data['active_officer_filter']) . '">';
        }

        $trackerControls = $this->renderPrintLayoutControls('short', 'landscape', [
            ['attr' => 'data-toggle-cover data-print-toggle="cover"', 'label' => 'Include Cover Directive', 'checked' => true],
            ['attr' => 'data-toggle-desc data-print-toggle="desc"', 'label' => 'Show Descriptions', 'checked' => true],
            ['attr' => 'data-print-toggle="links"', 'label' => 'Show Drive Links', 'checked' => true],
            ['attr' => 'data-print-toggle="remarks"', 'label' => 'Show QA Remarks', 'checked' => true],
            ['attr' => 'data-print-toggle="signoff"', 'label' => 'Show Verification &amp; Rev. History', 'checked' => true],
        ]);

        $toolbar = '<div class="print-toolbar">'
            . '<div class="print-toolbar-left">'
            . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="' . LayoutView::e($backHref) . '">&larr; Back to Tracker</a>'
            . '<form method="get" action="/tracker/print" class="print-prog-switch" data-auto-submit="1">'
            . $officerFilterHtml
            . '<label class="print-filter-lbl"><span>Program</span><select name="program" aria-label="Filter Program"><option value="">All</option>'
            . $this->optList(['BSCS' => 'BSCS', 'BSEMC' => 'BSEMC', 'BSIS' => 'BSIS'], $curProg)
            . '</select></label>'
            . '<label class="print-filter-lbl"><span>Type</span><select name="task_type" aria-label="Filter Type"><option value="">All</option>'
            . $this->optList(['DOCUMENT' => 'Document', 'EXECUTION' => 'Admin Task'], $curType)
            . '</select></label>'
            . '<label class="print-filter-lbl"><span>Status</span><select name="status" aria-label="Filter Status"><option value="">All</option>'
            . $this->optList(['Not Started' => 'Not Started', 'Drafting' => 'Drafting', 'For Review' => 'For Review', 'Finalized' => 'Finalized'], $curStat)
            . '</select></label>'
            . '<noscript><button type="submit" class="btn-acts btn-acts-outline btn-acts-sm">Load</button></noscript>'
            . '</form>'
            . '</div>'
            . '<div class="print-toolbar-right">'
            . $trackerControls
            . '<span class="print-hint-pill">' . $total . ' items &bull; ' . $pct . '%</span>'
            . '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-print-page>Print / Save PDF</button>'
            . '</div></div>';

        $areaSummaryBullets = '';
        $checklistRowsHtml = '';
        $earliestDue = '';

        foreach ($data['parts'] as $part) {
            if ($part['areas'] === []) {
                continue;
            }
            foreach ($part['areas'] as $area) {
                $items = $area['items'];
                $cnt = count($items);
                $fin = (int) $area['finalized'];
                $pts = 0.0;
                foreach ($items as $it) {
                    $pts += TrackerService::statusPoints((string) ($it['v4_status'] ?? 'Not Started'));
                    $dt = trim((string) ($it['target_gate_date'] ?? ''));
                    if ($dt !== '' && ($earliestDue === '' || $dt < $earliestDue)) {
                        $earliestDue = $dt;
                    }
                }
                $aPct = $cnt > 0 ? round(($pts / $cnt) * 100, 1) : 0.0;
                $areaSummaryBullets .= '<li><strong>' . LayoutView::e((string) $area['section_code']) . ' &mdash; ' . LayoutView::e((string) $area['title'])
                    . ' (' . $cnt . ($cnt === 1 ? ' item' : ' items') . '):</strong> '
                    . $fin . '/' . $cnt . ' Finalized (' . number_format($pts, 2) . ' pts &bull; ' . $aPct . '%)</li>';

                $checklistRowsHtml .= '<tr class="pchk-area-bar"><td colspan="7">'
                    . LayoutView::e(strtoupper((string) $part['label'])) . ' &bull; ' . LayoutView::e((string) $area['section_code']) . ' &mdash; ' . LayoutView::e((string) $area['title'])
                    . ' <span class="pchk-area-meta">(' . $fin . '/' . $cnt . ' Finalized &bull; ' . $aPct . '%)</span>'
                    . '</td></tr>';

                foreach ($items as $r) {
                    $isExec = (string) ($r['task_type'] ?? 'DOCUMENT') === 'EXECUTION';
                    $code = (string) ($r['doc_code'] ?: $r['item_code']);
                    $typeLbl = $isExec ? 'Admin Task' : 'Document';
                    $status = (string) ($r['v4_status'] ?? 'Not Started');
                    $ptsRow = number_format(TrackerService::statusPoints($status), 2);
                    $findingSummary = trim((string) ($r['finding_summary'] ?? ''));
                    $desc = trim((string) ($r['requirement_description'] ?? ''));
                    $progScope = trim((string) ($r['program_scope'] ?? 'BSCS / BSIS / BSEMC'));
                    $dueDate = trim((string) ($r['target_gate_date'] ?? '2027-01-09'));

                    $chkBox = static fn (bool $checked, string $label): string => '<div class="pchk-stage-item' . ($checked ? ' is-checked' : '') . '">'
                        . '<span class="pchk-box">' . ($checked ? '&#9745;' : '&#9744;') . '</span> ' . LayoutView::e($label) . '</div>';

                    $stageHtml = $chkBox($status === 'Not Started', 'Not Started (0.00)')
                        . $chkBox($status === 'Drafting', 'Drafting (0.25)')
                        . $chkBox($status === 'For Review', 'For Review (0.50)')
                        . $chkBox($status === 'Finalized', 'Finalized (1.00)');

                    $revUrl = trim((string) ($r['for_review_url'] ?? ''));
                    $finUrl = trim((string) ($r['finalized_url'] ?? ''));
                    if ($isExec) {
                        $proofHtml = '<div class="pchk-proof-line">&#9633; Action task &mdash; no PDF</div>';
                        if ($revUrl !== '') {
                            $proofHtml .= '<div class="pchk-proof-line">&#9745; Working Folder: <a class="ched-drive-link" href="' . LayoutView::e($revUrl) . '" target="_blank" rel="noopener">' . LayoutView::e($revUrl) . '</a></div>';
                        }
                        if ($finUrl !== '') {
                            $proofHtml .= '<div class="pchk-proof-line">&#9745; Final PDF: <a class="ched-drive-link" href="' . LayoutView::e($finUrl) . '" target="_blank" rel="noopener">' . LayoutView::e($finUrl) . '</a></div>';
                        }
                    } else {
                        $proofHtml = '<div class="pchk-proof-line">' . ($revUrl !== '' ? '&#9745;' : '&#9744;') . ' Working Folder'
                            . ($revUrl !== '' ? ': <a class="ched-drive-link" href="' . LayoutView::e($revUrl) . '" target="_blank" rel="noopener">' . LayoutView::e($revUrl) . '</a>' : '')
                            . '</div>'
                            . '<div class="pchk-proof-line">' . ($finUrl !== '' ? '&#9745;' : '&#9744;') . ' Final PDF'
                            . ($finUrl !== '' ? ': <a class="ched-drive-link" href="' . LayoutView::e($finUrl) . '" target="_blank" rel="noopener">' . LayoutView::e($finUrl) . '</a>' : '')
                            . '</div>';
                    }

                    $qaRemarks = '';
                    if (!empty($r['latest_finding']) && is_array($r['latest_finding'])) {
                        $lf = $r['latest_finding'];
                        $lfState = empty($lf['resolved_at']) ? 'OPEN' : 'RESOLVED';
                        $qaRemarks = '[' . $lfState . '] ' . (string) ($lf['body'] ?? '');
                    }

                    $checklistRowsHtml .= '<tr>'
                        . '<td class="pchk-code-col"><strong>' . LayoutView::e($code) . '</strong><div class="pchk-sub">' . LayoutView::e($typeLbl) . '</div><div class="pchk-sub">' . $ptsRow . ' pt</div></td>'
                        . '<td><div><strong>' . LayoutView::e((string) $area['section_code']) . '</strong></div>'
                        . ($findingSummary !== '' ? '<div class="pchk-sub mt-xs">' . LayoutView::e($findingSummary) . '</div>' : '<div class="pchk-sub muted-sm">CHED Instrument Criterion</div>')
                        . '</td>'
                        . '<td><strong>' . LayoutView::e((string) $r['required_artifact']) . '</strong>'
                        . ($desc !== '' ? '<div class="pchk-sub pchk-req-desc mt-xs">' . LayoutView::e($desc) . '</div>' : '')
                        . '</td>'
                        . '<td><div><strong>' . LayoutView::e($progScope) . '</strong></div>'
                        . '<div class="pchk-sub mt-xs">Lead: ' . LayoutView::e((string) ($r['lead_name'] ?? '')) . '</div>'
                        . (!empty($r['co_owner_name']) ? '<div class="pchk-sub">Co: ' . LayoutView::e((string) $r['co_owner_name']) . '</div>' : '')
                        . '</td>'
                        . '<td class="pchk-date-col">' . LayoutView::e($dueDate) . '</td>'
                        . '<td class="pchk-status-col">' . $stageHtml . '<div class="pchk-proof-wrap">' . $proofHtml . '</div></td>'
                        . '<td class="pchk-remarks-col">' . ($qaRemarks !== '' ? '<div class="pchk-sub">' . LayoutView::e($qaRemarks) . '</div>' : '<span class="pchk-sub">&mdash;</span>') . '</td>'
                        . '</tr>';
                }
            }
        }

        if ($checklistRowsHtml === '') {
            $checklistRowsHtml = '<tr><td colspan="7" class="pchk-empty">No assigned requirements or tasks match the selected filter.</td></tr>';
        }
        $targetDisplay = $earliestDue !== '' ? $earliestDue : '2027-01-09';
        $todayStr = date('F j, Y');
        $todayIso = date('Y-m-d');

        $html = '<div class="ched-print-wrap">'
            . $toolbar
            . $this->renderCyclePrintWatermark($activeCycle)
            . '<div class="print-stage">'
            . '<div class="ched-print-sheet pchk-sheet is-paper-short is-orient-landscape" id="pchk-sheet" data-default-paper="short" data-default-orientation="landscape">'
            // Page 1: Cover Directive
            . '<div class="pchk-cover-page">'
            . '<div class="print-page-badge">Page 1 &mdash; Official Compliance Directive</div>'
            . '<div class="pchk-letterhead">'
            . '<img src="/assets/acts-seal.png" alt="ACTS Seal" class="pchk-seal-img">'
            . '<div>'
            . '<div class="pchk-school-name">ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL &amp; COLLEGES, INC.</div>'
            . '<div class="pchk-school-motto">&ldquo;Educating Minds, Upgrading Skills, Building Character Lives for the Glory of God.&rdquo;</div>'
            . '<div class="pchk-office-line">OFFICE OF THE PRESIDENT &nbsp;|&nbsp; CHED-NCR RQAT COMPLIANCE STEERING COMMITTEE</div>'
            . '</div></div>'
            . '<div class="pchk-rule-double"></div>'
            . '<div class="pchk-date-ref"><div><strong>Date:</strong> ' . LayoutView::e($todayStr) . '</div><div><strong>Reference No.:</strong> ' . LayoutView::e($refCode) . '</div></div>'
            . '<div class="pchk-addressee">'
            . '<div class="pchk-pic-name">' . LayoutView::e(strtoupper($picName)) . '</div>'
            . '<div>' . LayoutView::e($picTitle) . '</div>'
            . '<div>Asian Christian Technological School &amp; Colleges, Inc. (ACTS Colleges)</div>'
            . '<div>Taguig City, Metro Manila</div>'
            . '</div>'
            . '<p class="pchk-subject"><strong>SUBJECT: CHED-NCR RQAT REMEDIATION COMPLIANCE DIRECTIVE &amp; GRANULAR PERSONAL CHECKLIST (AY 2027&ndash;2028 INITIAL PERMIT: ' . LayoutView::e($scopeLabel) . ')</strong></p>'
            . '<p>Following the Commission on Higher Education &ndash; National Capital Region (CHED-NCR) Regional Quality Assessment Team (RQAT) evaluation, our applications for Initial Government Permit (AY 2027&ndash;2028) for BS Computer Science (BSCS), BS Information Systems (BSIS), and BS Entertainment and Multimedia Computing (BSEMC) require complete documentary and operational compliance on or before January 28, 2027.</p>'
            . '<p>You are designated as the accountable Person-In-Charge (PIC) for <strong>' . $total . '</strong> granular compliance deliverable(s) summarized below and itemized in Attachment A (Controlled Form <strong>ACTS-RQAT-FM-001</strong>):</p>'
            . '<ul class="pchk-summary-list">' . ($areaSummaryBullets !== '' ? $areaSummaryBullets : '<li>No active deliverables matched the current filter.</li>') . '</ul>'
            . '<div class="pchk-milestones-box">'
            . '<div class="pchk-milestones-title">SUBMISSION MILESTONES &amp; INSTRUCTIONS:</div>'
            . '<ol>'
            . '<li><strong>Phased Internal Gates:</strong> Submit verified Working Folder drafts and locked Read-Only Final PDFs to the designated CHED Google Drive folder (with &ldquo;Viewer&rdquo; access and zero 0-byte files) on or before <strong>' . LayoutView::e($targetDisplay) . '</strong>.</li>'
            . '<li><strong>Document Control &amp; Metadata Hygiene:</strong> Maintained manuals, policies, plans, and curricula must follow ACTS-QA-FM-001 document control standards and be scrubbed of any external institutional or non-ACTS template references.</li>'
            . '<li><strong>Joint PIC Coordination &amp; Progress Traceability:</strong> For joint PIC lines, coordinate directly with your co-assigned unit head(s) and update each stage (<em>Not Started &rarr; Drafting &rarr; For Review &rarr; Finalized</em>) in the portal.</li>'
            . '</ol></div>'
            . '<div class="pchk-cover-sigs">'
            . '<div><div class="pchk-sig-lbl">Respectfully yours,</div><div class="pchk-sig-space"></div>'
            . '<div class="pchk-sig-name">RQAT Compliance Steering Committee</div><div class="pchk-sub">Asian Christian Technological School &amp; Colleges, Inc.</div></div>'
            . '<div><div class="pchk-sig-lbl">Received &amp; Acknowledged by:</div><div class="pchk-sig-space"></div>'
            . '<div class="pchk-sig-name">' . LayoutView::e(strtoupper($picName)) . '</div><div class="pchk-sub">' . LayoutView::e($picTitle) . '</div>'
            . '<div class="pchk-sub mt-xs">Date Received: __________________________</div></div>'
            . '</div>'
            . '<div class="pchk-footer-bar"><span>OFFICIAL CORRESPONDENCE (' . LayoutView::e($refCode) . ') | Template: ACTS-RQAT-FM-001</span><span>CHED MORPHE (CMO No. 40, s. 2008) &amp; CMO No. 46, s. 2012 (IQAA) Aligned</span></div>'
            . '</div>'

            // Page 2+: Attachment A
            . '<div class="pchk-attachment-page">'
            . '<div class="print-page-badge">Attachment A &mdash; Granular Personal Checklist (ACTS-RQAT-FM-001)</div>'
            . '<table class="pchk-form-hdr"><tr>'
            . '<td class="pchk-hdr-logo"><img src="/assets/acts-seal.png" alt="ACTS Seal" class="pchk-seal-sm"></td>'
            . '<td class="pchk-hdr-center"><div class="pchk-school-name-sm">ASIAN CHRISTIAN TECHNOLOGICAL SCHOOL &amp; COLLEGES, INC.</div>'
            . '<div class="pchk-school-motto">&ldquo;Educating Minds, Upgrading Skills, Building Character Lives for the Glory of God.&rdquo;</div>'
            . '<div><strong>ATTACHMENT A: GRANULAR PER-REQUIREMENT / PER-TASK CHECKLIST (' . LayoutView::e($refCode) . ')</strong></div></td>'
            . '<td class="pchk-hdr-meta">'
            . '<div><strong>Document Code:</strong> ACTS-RQAT-FM-001</div>'
            . '<div><strong>Rev. No. / Status:</strong> Rev. 00 | CONTROLLED COPY</div>'
            . '<div><strong>Effective Date:</strong> ' . LayoutView::e($todayIso) . '</div>'
            . '</td></tr></table>'

            . '<h1 class="sr-only">Per-Person RQAT Compliance Checklist — ' . LayoutView::e($picName) . '</h1>'
            . '<div class="pchk-sec-heading">1. Document Classification, Assignment &amp; Regulatory Mapping</div>'
            . '<table class="pchk-meta-grid"><thead><tr>'
            . '<th>Assigned PIC &amp; Office</th><th>Scope &amp; Track</th><th>Retention (ACTS-QA-LST-003)</th><th>Granular Items, Progress &amp; Deadlines</th>'
            . '</tr></thead><tbody><tr>'
            . '<td><strong>' . LayoutView::e($picName) . '</strong><div class="pchk-sub">' . LayoutView::e($picTitle) . '</div></td>'
            . '<td>Retained Record (Executed Checklist)<div class="pchk-sub">Programs: ' . LayoutView::e($scopeLabel) . '</div></td>'
            . '<td>Permanent (GP/GR Compliance File)<div class="pchk-sub">Access: DCO / Steering Committee</div></td>'
            . '<td><strong>Total Items: ' . $total . '</strong> &bull; <strong>Progress: ' . $pct . '% (' . $earned . '/' . $total . ' pts)</strong>'
            . '<div class="pchk-sub">Not Started: ' . (int) ($sc['Not Started'] ?? 0) . ' &bull; Drafting: ' . (int) ($sc['Drafting'] ?? 0) . ' &bull; For Review: ' . (int) ($sc['For Review'] ?? 0) . ' &bull; Finalized: ' . (int) ($sc['Finalized'] ?? 0) . '</div>'
            . '<div class="pchk-sub">Target Gate: ' . LayoutView::e($targetDisplay) . ' &bull; CHED Hard Stop: 2027-01-28</div></td>'
            . '</tr></tbody></table>'

            . '<div class="pchk-sec-heading">2. Granular Per-Requirement, Per-Task Remediation Checklist (' . LayoutView::e($refCode) . ')</div>'
            . '<table class="ched-eval-table pchk-table"><thead><tr>'
            . '<th>Code &amp; Type</th><th>Criterion &amp; RQAT Finding Ref.</th><th>Specific Document / Artifact Required</th><th>Program / PIC &amp; Co-Owner</th><th>Target Date</th><th>Status &amp; Progress Traceability</th><th class="pchk-remarks-col">QA Remarks</th>'
            . '</tr></thead><tbody>' . $checklistRowsHtml . '</tbody></table>'

            . '<div class="pchk-signoff-section">'
            . '<div class="pchk-sec-heading">3. Role-Based Verification &amp; Authorization</div>'
            . $pchkApprovalTable

            . '<div class="pchk-sec-heading">4. Revision History</div>'
            . '<table class="ched-eval-table pchk-rev-table"><thead><tr>'
            . '<th>Rev. No.</th><th>Effective Date</th><th>Section</th><th>Summary of Change</th><th>Reason / Audit Ref.</th><th>Approved By</th>'
            . '</tr></thead><tbody><tr>'
            . '<td>Rev. 00</td><td>' . LayoutView::e($todayIso) . '</td><td>All</td><td>Generated Per-Person RQAT Compliance Checklist (' . LayoutView::e($refCode) . ').</td><td>CHED-NCR RQAT Ref. 2026-11-16684</td><td>RQAT Compliance Steering Committee</td>'
            . '</tr></tbody></table>'
            . '</div>'
            . '<div class="pchk-footer-bar"><span>CONTROLLED FORM (ACTS-RQAT-FM-001, Rev. 00) | Retention: Permanent (GP/GR Compliance File)</span><span>CHED MORPHE (CMO No. 40, s. 2008) &amp; CMO No. 46, s. 2012 (IQAA) Aligned</span></div>'
            . '</div>'
            . '</div></div></div>';

        return LayoutView::render('Print / Preview Personal Checklist — ' . $picName, $html, $session, $cycleCtx);
    }

    /**
     * Shared Paper Size (Short/Folio), Orientation (Portrait/Landscape), and Detail Visibility controls.
     *
     * @param array<int, array{attr: string, label: string, checked: bool}> $toggles
     */
    private function renderPrintLayoutControls(string $defaultPaper, string $defaultOrientation, array $toggles): string
    {
        $defaultLabel = ($defaultPaper === 'folio' ? 'Folio' : 'Short') . ' · ' . ucfirst($defaultOrientation);
        $paperOpts = $this->optList([
            'short' => 'Short (8.5" x 11")',
            'folio' => 'Folio (8.5" x 13")',
        ], $defaultPaper);
        $orientOpts = $this->optList([
            'landscape' => 'Landscape',
            'portrait' => 'Portrait',
        ], $defaultOrientation);

        $toggleItems = '';
        foreach ($toggles as $t) {
            $chk = !empty($t['checked']) ? ' checked' : '';
            $toggleItems .= '<label class="print-cover-toggle"><input type="checkbox"' . $chk . ' ' . $t['attr'] . '> ' . $t['label'] . '</label>';
        }

        return '<div class="popover-anchor">'
            . '<button type="button" id="print-setup-btn" class="btn-acts btn-acts-outline btn-acts-sm" data-popover-btn="print-setup-popover" aria-expanded="false" aria-controls="print-setup-popover">'
            . 'Page Setup: <span data-print-layout-badge>' . LayoutView::e($defaultLabel) . '</span> &#9662;</button>'
            . '<div id="print-setup-popover" class="popover-menu" hidden>'
            . '<div class="popover-head"><span>Paper &amp; Print Details</span></div>'
            . '<div class="print-setup-grid">'
            . '<div><label for="ps-paper">Paper Size</label><select id="ps-paper" class="print-select" data-print-paper aria-label="Paper Size">' . $paperOpts . '</select></div>'
            . '<div><label for="ps-orient">Orientation</label><select id="ps-orient" class="print-select" data-print-orientation aria-label="Orientation">' . $orientOpts . '</select></div>'
            . '</div>'
            . '<div class="popover-head"><span>Customize Details</span></div>'
            . '<div class="stack-form">' . $toggleItems . '</div>'
            . '</div></div>';
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
}
