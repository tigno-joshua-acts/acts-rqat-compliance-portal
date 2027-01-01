<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\DashboardService;
use App\Domain\EvaluationService;
use App\Domain\PresenceService;
use App\Domain\TrackerService;
use App\Domain\CycleService;
use App\Security\QrSvgRenderer;
use App\Security\SessionManager;
use App\Security\Rbac;
use PDO;
use RuntimeException;

/**
 * V4 Streamlined Portal Controller:
 * - Unified Compliance Dashboard (/)
 * - Per-Person Tracker (/tracker)
 * - Per-Program Evaluation Tool (/evaluation-tool)
 * - Unified Area Focus Workbench (/criterion)
 * - JSON APIs (/api/tracker/*, /api/evaluation/*, /api/presence/ping)
 */
final class PortalController
{
    private int $viewerOfficerId = 0;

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
            'programs' => $svc->listActivePrograms(),
            'can_manage' => Rbac::canManageCycles($session['roles'] ?? []),
        ];
    }

    /**
     * Dedicated Compliance Cycles Workspace (GET /cycles).
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showCycles(array $session, array $query = []): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $allCycles = $cycleCtx['cycles'];
        $canManage = !empty($cycleCtx['can_manage']);
        $csrf = LayoutView::e((string) $session['csrf_token']);
        $cycleSvc = new CycleService($this->pdo);

        $fAy = trim((string) ($query['academic_year'] ?? ''));
        $fStage = strtoupper(trim((string) ($query['stage'] ?? '')));
        $fStat = strtoupper(trim((string) ($query['cycle_status'] ?? '')));
        $fQ = trim((string) ($query['q'] ?? ''));
        $filtered = $cycleSvc->listCycles([
            'academic_year' => $fAy,
            'stage' => $fStage,
            'cycle_status' => $fStat,
        ]);
        if ($fQ !== '') {
            $needle = strtolower($fQ);
            $filtered = array_values(array_filter($filtered, static function (array $cy) use ($needle): bool {
                $hay = strtolower(
                    (string) ($cy['cycle_title'] ?? '') . ' '
                    . (string) ($cy['cycle_code'] ?? '') . ' '
                    . (string) ($cy['ched_ref_no'] ?? '') . ' '
                    . (string) ($cy['program_scope_csv'] ?? '') . ' '
                    . (string) ($cy['program_code'] ?? '')
                );
                return str_contains($hay, $needle);
            }));
        }

        $totalCycles = count($allCycles);
        $activeCount = 0;
        $hostCount = 0;
        $lockedCount = 0;
        $hostLabel = 'None';
        $ayOptions = [];
        $codeById = [];
        foreach ($allCycles as $cy) {
            $cid = (int) $cy['cycle_id'];
            $codeById[$cid] = (string) ($cy['cycle_code'] ?? ('CYC-' . $cid));
            $ayOptions[(string) $cy['academic_year']] = (string) $cy['academic_year'];
            if ((string) $cy['cycle_status'] === 'ACTIVE') {
                $activeCount++;
            } else {
                $lockedCount++;
            }
            if (empty($cy['part1_host_cycle_id'])) {
                $hostCount++;
                $hostLabel = (string) $cy['stage'] . ' ' . preg_replace('/^AY\s*/i', '', (string) $cy['academic_year']);
            }
        }

        $actStats = $activeCycle;
        foreach ($allCycles as $cy) {
            if ((int) $cy['cycle_id'] === (int) ($activeCycle['cycle_id'] ?? 0)) {
                $actStats = $cy;
                break;
            }
        }
        $actOwn = (int) ($actStats['own_deliverable_count'] ?? 0);
        $actFin = (int) ($actStats['own_finalized_count'] ?? 0);
        $actPct = $actOwn > 0 ? round(($actFin / $actOwn) * 100, 1) : 0.0;
        $hardStopRaw = (string) ($activeCycle['ched_hard_stop_date'] ?? '');
        $daysLeft = $hardStopRaw !== '' ? max(0, (int) ceil((strtotime($hardStopRaw) - time()) / 86400)) . ' Days' : 'Not Set';
        $hardStopSub = $hardStopRaw !== '' ? date('M j, Y', strtotime($hardStopRaw)) . ' • ' . (string) $activeCycle['stage'] : 'Set CHED Hard-Stop date';

        $kpiHtml = '<section class="kpi-grid mb-md" aria-label="Cycles Summary">'
            . '<article class="kpi-tile"><span class="kpi-label">Total Cycles</span><span class="kpi-value">' . $totalCycles . '</span><span class="kpi-note">' . $activeCount . ' Active &bull; ' . $lockedCount . ' Locked/Archived</span></article>'
            . '<article class="kpi-tile"><span class="kpi-label">Part I Host Cycle</span><span class="kpi-value kpi-value-sm">' . LayoutView::e($hostLabel) . '</span><span class="kpi-note">' . $hostCount . ' Institutional Part I owner(s)</span></article>'
            . '<article class="kpi-tile kpi-ok"><span class="kpi-label">Active Cycle Readiness</span><span class="kpi-value">' . $actPct . '%</span><span class="kpi-note">' . $actFin . ' / ' . $actOwn . ' finalized locked PDFs</span></article>'
            . '<article class="kpi-tile kpi-warn"><span class="kpi-label">Next Hard-Stop Gate</span><span class="kpi-value">' . LayoutView::e($daysLeft) . '</span><span class="kpi-note">' . LayoutView::e($hardStopSub) . '</span></article>'
            . '</section>';

        $ayOptsHtml = '<option value="">All Academic Years</option>' . $this->optList($ayOptions, $fAy);
        $stageOptsHtml = '<option value="">All Stages</option>' . $this->optList(['GP' => 'Initial GP', 'RENEWAL' => 'Permit Renewal', 'GR' => 'Government Recognition'], $fStage);
        $statOptsHtml = '<option value="">All Statuses</option>' . $this->optList(['ACTIVE' => 'Active', 'LOCKED' => 'Locked', 'ARCHIVED' => 'Archived'], $fStat);

        $filterHtml = '<form method="get" action="/cycles" class="cycles-filter-bar">'
            . '<div class="cycles-filter-controls">'
            . '<label class="sr-only" for="cyf-ay">Academic Year</label><select id="cyf-ay" name="academic_year">' . $ayOptsHtml . '</select>'
            . '<label class="sr-only" for="cyf-stage">CHED Stage</label><select id="cyf-stage" name="stage">' . $stageOptsHtml . '</select>'
            . '<label class="sr-only" for="cyf-stat">Status</label><select id="cyf-stat" name="cycle_status">' . $statOptsHtml . '</select>'
            . '<label class="sr-only" for="cyf-q">Search cycles</label><input id="cyf-q" type="search" name="q" value="' . LayoutView::e($fQ) . '" placeholder="Search CHED Ref. or program...">'
            . '<button type="submit" class="btn-acts btn-acts-outline btn-acts-sm">Filter</button>'
            . ($fAy !== '' || $fStage !== '' || $fStat !== '' || $fQ !== '' ? '<a href="/cycles" class="btn-acts btn-acts-outline btn-acts-sm">Reset</a>' : '')
            . '</div>'
            . '<span class="muted-sm">Showing <strong>' . count($filtered) . '</strong> cycle(s)</span>'
            . '</form>';

        $byAy = [];
        foreach ($filtered as $cy) {
            $byAy[(string) $cy['academic_year']][] = $cy;
        }

        $activeId = (int) $activeCycle['cycle_id'];
        $groupsHtml = '';
        foreach ($byAy as $ay => $items) {
            $cards = '';
            foreach ($items as $cy) {
                $cid = (int) $cy['cycle_id'];
                $cStat = (string) $cy['cycle_status'];
                $cStage = CycleService::stageLabel((string) $cy['stage']);
                $cProgs = (string) ($cy['program_scope_csv'] ?: $cy['program_code']);
                $delivCnt = (int) ($cy['own_deliverable_count'] ?? 0);
                $finCnt = (int) ($cy['own_finalized_count'] ?? 0);
                $sharedCnt = (int) ($cy['shared_part1_count'] ?? 0);
                $sharedFin = (int) ($cy['shared_part1_finalized_count'] ?? 0);
                $pct = $delivCnt > 0 ? round(($finCnt / $delivCnt) * 100, 1) : 0.0;
                $hostId = !empty($cy['part1_host_cycle_id']) ? (int) $cy['part1_host_cycle_id'] : null;
                $hostAttr = $hostId === null ? '1' : '0';
                $part1Badge = $hostId === null
                    ? '<span class="badge-acts badge-info">Part I Host</span>'
                    : '<span class="badge-acts">Inherits Part I &bull; ' . LayoutView::e($codeById[$hostId] ?? ('#' . $hostId)) . '</span>';
                $isDef = (int) ($cy['is_default'] ?? 0) === 1;
                $isCur = $cid === $activeId;

                $primaryAct = '';
                $moreItems = '';
                if (!$isCur) {
                    $primaryAct = '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-switch-active-cycle="' . $cid . '" data-csrf="' . $csrf . '">Switch View</button>';
                }
                if ($canManage) {
                    if ($cStat === 'ACTIVE') {
                        $editJson = LayoutView::e((string) json_encode([
                            'cycle_id' => $cid,
                            'cycle_title' => (string) $cy['cycle_title'],
                            'ched_ref_no' => (string) ($cy['ched_ref_no'] ?? ''),
                            'internal_gate_date' => (string) ($cy['internal_gate_date'] ?? ''),
                            'ched_hard_stop_date' => (string) ($cy['ched_hard_stop_date'] ?? ''),
                            'program_scope_csv' => $cProgs,
                        ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT));
                        $editBtn = '<button type="button" class="' . ($primaryAct === '' ? 'btn-acts btn-acts-outline btn-acts-sm' : 'popover-item-btn') . '" data-edit-cycle="' . $editJson . '">Edit Metadata</button>';
                        if ($primaryAct === '') {
                            $primaryAct = $editBtn;
                        } else {
                            $moreItems .= $editBtn;
                        }
                        if (!$isDef) {
                            $moreItems .= '<button type="button" class="popover-item-btn" data-cycle-default="' . $cid . '" data-csrf="' . $csrf . '">Set as Default</button>';
                        }
                        $moreItems .= '<button type="button" class="popover-item-btn" data-cycle-status-btn="' . $cid . ':LOCKED" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Lock Cycle</button>';
                        $moreItems .= '<button type="button" class="popover-item-btn is-danger" data-cycle-status-btn="' . $cid . ':ARCHIVED" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Archive Cycle</button>';
                    } else {
                        $reopenBtn = '<button type="button" class="' . ($primaryAct === '' ? 'btn-acts btn-acts-outline btn-acts-sm' : 'popover-item-btn') . '" data-cycle-status-btn="' . $cid . ':ACTIVE" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Reopen Cycle</button>';
                        if ($primaryAct === '') {
                            $primaryAct = $reopenBtn;
                        } else {
                            $moreItems .= $reopenBtn;
                        }
                    }
                }
                $actions = $primaryAct;
                if ($moreItems !== '') {
                    $popId = 'cy-more-' . $cid;
                    $actions .= '<div class="popover-anchor">'
                        . '<button type="button" class="row-more-btn" data-popover-btn="' . $popId . '" aria-expanded="false" aria-haspopup="true" aria-label="More cycle actions">&hellip;</button>'
                        . '<div id="' . $popId . '" class="popover-menu is-narrow" hidden>' . $moreItems . '</div>'
                        . '</div>';
                }

                $ownCount = $sharedCnt > 0 ? max(0, $delivCnt - $sharedCnt) : $delivCnt;
                $ownFin = $sharedCnt > 0 ? max(0, $finCnt - $sharedFin) : $finCnt;
                $ownPct = $ownCount > 0 ? round(($ownFin / $ownCount) * 100) : round($pct);
                $sharedPct = $sharedCnt > 0 ? round(($sharedFin / $sharedCnt) * 100) : 0;

                $subFlags = [];
                if ($isDef) {
                    $subFlags[] = 'Default';
                }
                if ($isCur) {
                    $subFlags[] = 'Active View';
                }
                $hostRoleText = $hostId === null ? 'Part I Host' : 'Inherits Part I (' . ($codeById[$hostId] ?? ('#' . $hostId)) . ')';
                $footNote = $hostId === null
                    ? 'Master owner of Institutional Part I'
                    : 'Read-only Part I link from ' . ($codeById[$hostId] ?? ('#' . $hostId));

                $progBox = '<div class="cycle-progress-group">'
                    . '<div class="cycle-prog-row">'
                    . '<div class="cycle-prog-head"><span class="cycle-prog-label">' . ($sharedCnt > 0 ? 'Own Part II (Program-Specific)' : 'Cycle Deliverables') . '</span>'
                    . '<span class="cycle-prog-val">' . $ownPct . '% &bull; ' . $ownFin . ' / ' . $ownCount . '</span></div>'
                    . '<div class="progress-track"><div class="progress-fill" data-width="' . min(100, (int) $ownPct) . '%"></div></div>'
                    . '</div>'
                    . ($sharedCnt > 0
                        ? '<div class="cycle-prog-row">'
                        . '<div class="cycle-prog-head"><span class="cycle-prog-label">Shared Part I (Institutional ' . ($hostId === null ? 'Host' : 'Inherited') . ')</span>'
                        . '<span class="cycle-prog-val">' . $sharedPct . '% &bull; ' . $sharedFin . ' / ' . $sharedCnt . '</span></div>'
                        . '<div class="progress-track"><div class="progress-fill bar-fill-warn" data-width="' . min(100, (int) $sharedPct) . '%"></div></div>'
                        . '</div>'
                        : '')
                    . '</div>';

                $cards .= '<article class="cycle-card' . ($hostId === null ? ' is-host' : '') . ($isCur ? ' is-current' : '') . '">'
                    . '<div class="cycle-card-top"><div>'
                    . '<h3 class="cycle-card-name">' . LayoutView::e((string) $cy['cycle_title']) . '</h3>'
                    . '<div class="cycle-card-meta">' . (!empty($cy['ched_ref_no']) ? LayoutView::e((string) $cy['ched_ref_no']) . ' &bull; ' : '') . LayoutView::e($cProgs) . ($subFlags !== [] ? ' &bull; ' . LayoutView::e(implode(' • ', $subFlags)) : '') . '</div>'
                    . '<div class="cycle-card-meta">Internal Gate: ' . LayoutView::e((string) ($cy['internal_gate_date'] ?: 'Not set')) . ' &bull; Hard-Stop: ' . LayoutView::e((string) ($cy['ched_hard_stop_date'] ?: 'Not set')) . '</div>'
                    . '</div><div class="cycle-card-badges">'
                    . '<span class="badge-acts ' . ($cStat === 'ACTIVE' ? 'badge-ok' : 'badge-warn') . '">' . LayoutView::e($cStat) . '</span>'
                    . '<span class="badge-acts ' . ($hostId === null ? 'badge-info' : 'badge-neutral') . '">' . LayoutView::e($hostRoleText) . '</span>'
                    . '</div></div>'
                    . $progBox
                    . '<div class="cycle-card-foot"><span class="cycle-foot-note">' . LayoutView::e($footNote) . '</span>'
                    . ($actions !== '' ? '<div class="row-actions-wrap">' . $actions . '</div>' : '')
                    . '</div></article>';
            }
            $stagesSeen = array_map(static fn (array $x): string => strtoupper((string) ($x['stage'] ?? '')), $items);
            $stepperHtml = '<div class="ay-stepper" aria-label="Stage Progression">'
                . '<span class="ay-step-pill' . (in_array('GP', $stagesSeen, true) ? ' is-active' : '') . '">1. Initial GP</span>'
                . '<span aria-hidden="true">&rarr;</span>'
                . '<span class="ay-step-pill' . (in_array('RENEWAL', $stagesSeen, true) ? ' is-prep' : '') . '">2. Permit Renewal</span>'
                . '<span aria-hidden="true">&rarr;</span>'
                . '<span class="ay-step-pill' . (in_array('GR', $stagesSeen, true) ? ' is-active' : '') . '">3. Gov. Recognition</span>'
                . '</div>';
            $groupsHtml .= '<section class="ay-section"><div class="ay-head-row"><h2 class="ay-title">' . LayoutView::e($ay) . '</h2>' . $stepperHtml . '</div><div class="cycle-dir-grid">' . $cards . '</div></section>';
        }
        if ($groupsHtml === '') {
            $groupsHtml = '<section class="panel-card mb-md"><div class="panel-body"><p class="muted-sm">No compliance cycles match the selected filters.</p></div></section>';
        }

        $manageHtml = '';
        if ($canManage) {
            $hostOpts = '';
            $targetOpts = '';
            foreach ($allCycles as $cy) {
                $cid = (int) $cy['cycle_id'];
                if ((string) $cy['cycle_status'] === 'ACTIVE') {
                    if (empty($cy['part1_host_cycle_id'])) {
                        $hostOpts .= '<option value="' . $cid . '">' . LayoutView::e((string) $cy['academic_year'] . ' • ' . (string) $cy['cycle_code']) . '</option>';
                    }
                    $targetOpts .= '<option value="' . $cid . '">' . LayoutView::e((string) $cy['academic_year'] . ' • ' . (string) $cy['cycle_code']) . '</option>';
                }
            }
            $defaultNextAy = CycleService::nextAcademicYear((string) ($activeCycle['academic_year'] ?? ''));

            $editScopeChecks = '';
            foreach ($cycleCtx['programs'] as $pr) {
                $pc = (string) ($pr['program_code'] ?? '');
                $editScopeChecks .= '<label class="program-scope-pill"><input type="checkbox" value="' . LayoutView::e($pc) . '" data-scope-check="ec-scope"> ' . LayoutView::e($pc) . '</label>';
            }

            $manageHtml = '<div id="modal-create-cycle" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-create-cycle-title" hidden>'
                . '<div class="v5-modal">'
                . '<div class="v5-modal-header"><div><h3 id="modal-create-cycle-title" class="v5-modal-title">Guided Cycle Creation</h3>'
                . '<p class="v5-modal-sub">2-Step Setup &bull; Identity, CHED Dates &amp; Part I Carry-Forward</p></div>'
                . '<button type="button" class="v5-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
                . '<div class="v5-modal-body">'
                . LayoutView::renderCycleCreateForm('form-cycles-page-create', 'cyp', $allCycles, $cycleCtx['programs'], $defaultNextAy, $csrf, true)
                . '</div></div></div>'
                . '<div id="modal-transfer-part1" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-transfer-part1-title" hidden>'
                . '<div class="v5-modal">'
                . '<div class="v5-modal-header"><div><h3 id="modal-transfer-part1-title" class="v5-modal-title">Transfer Part I Ownership</h3>'
                . '<p class="v5-modal-sub">Admin Action &bull; Reassign Institutional Criteria 1.1&ndash;1.13 Host</p></div>'
                . '<button type="button" class="v5-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
                . '<form id="form-cycles-page-transfer" data-api-form="/api/cycles/transfer-part1">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<div class="v5-modal-body">'
                . '<div class="alert alert-err" data-wiz-err hidden></div>'
                . '<div class="cycle-warn-box">Transferring Part I moves master edit rights for institutional criteria to another active cycle in the same Academic Year. Existing finalized PDFs remain preserved.</div>'
                . '<div class="form-field"><label for="cyp-from">From Current Part I Host</label><select id="cyp-from" name="from_cycle_id">' . $hostOpts . '</select></div>'
                . '<div class="form-field"><label for="cyp-to">To Target Active Cycle</label><select id="cyp-to" name="to_cycle_id">' . $targetOpts . '</select></div>'
                . '<label class="print-cover-toggle"><input type="checkbox" required> I confirm all inheriting cycles in this Academic Year should re-point their Part I links to the new host.</label>'
                . '</div>'
                . '<div class="v5-modal-footer"><span class="muted-sm">Same-AY Guarded</span><div class="v5-modal-footer-right">'
                . '<button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button>'
                . '<button type="submit" class="btn-acts btn-acts-primary">Transfer Part I Ownership</button>'
                . '</div></div></form></div></div>'
                . '<div id="modal-edit-cycle" class="modal-backdrop" role="dialog" aria-modal="true" aria-labelledby="modal-edit-cycle-title" hidden>'
                . '<div class="v5-modal">'
                . '<div class="v5-modal-header"><div><h3 id="modal-edit-cycle-title" class="v5-modal-title">Edit Compliance Cycle Metadata</h3>'
                . '<p class="v5-modal-sub">Update CHED-NCR Reference Number &amp; Gate Deadlines</p></div>'
                . '<button type="button" class="v5-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
                . '<form data-api-form="/api/cycles/update">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="cycle_id" id="ec-id">'
                . '<div class="v5-modal-body">'
                . '<div class="alert alert-err" data-wiz-err hidden></div>'
                . '<div class="form-field"><label for="ec-title">Cycle Title</label><input type="text" name="cycle_title" id="ec-title" required></div>'
                . '<div class="form-field"><label for="ec-ref">CHED-NCR Ref. No.</label><input type="text" name="ched_ref_no" id="ec-ref"></div>'
                . '<div class="form-field"><label id="ec-scope-lbl">Included Programs (Multi-Select)</label>'
                . '<input type="hidden" name="program_scope_csv" id="ec-scope">'
                . '<div class="program-scope-pills" role="group" aria-labelledby="ec-scope-lbl" data-scope-group="ec-scope">' . $editScopeChecks . '</div></div>'
                . '<div class="form-grid-2">'
                . '<div class="form-field"><label for="ec-gate">Internal Gate Date</label><input type="date" name="internal_gate_date" id="ec-gate"></div>'
                . '<div class="form-field"><label for="ec-hard">CHED Hard-Stop Date</label><input type="date" name="ched_hard_stop_date" id="ec-hard"></div>'
                . '</div></div>'
                . '<div class="v5-modal-footer"><span class="muted-sm">Active Cycle</span><div class="v5-modal-footer-right">'
                . '<button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button>'
                . '<button type="submit" class="btn-acts btn-acts-primary">Save Cycle Metadata</button>'
                . '</div></div></form></div></div>';
        } else {
            $manageHtml = '<div class="alert alert-info">Read-Only View: Only Secretariat, MIS Admin, or Super Admin may create, edit, lock, or transfer compliance cycles.</div>';
        }

        $guide = LayoutView::v4GuideBanner(
            'Manage CHED Initial GP, Annual Permit Renewal, and Government Recognition filings across Academic Years and programs.',
            'Switch active views, filter cycles, monitor per-cycle completion, create carry-forward cycles, or transfer Part I host ownership.',
            '1) Review active cycles grouped by Academic Year -> 2) Create a new cycle with optional carry-forward -> 3) Lock completed cycles to preserve audit history.'
        );

        $part1Callout = '<div class="part1-callout">'
            . '<div class="part1-callout-body"><h2>Institutional Part I Ownership &amp; Inheritance</h2>'
            . '<p>Each Academic Year designates one <strong>Part I Host</strong> cycle for shared institutional criteria (SEC, Fire Safety, CHED Fees, HR). Other stages in the same Academic Year inherit Part I read-only to prevent duplicate filing.</p></div>'
            . ($canManage ? '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-open-modal="modal-transfer-part1">Transfer Part I Ownership</button>' : '')
            . '</div>';

        $helpPopover = '<div class="popover-anchor">'
            . '<button type="button" id="cycles-help-btn" class="btn-acts btn-acts-outline btn-acts-sm" data-popover-btn="cycles-help-popover" aria-expanded="false" aria-controls="cycles-help-popover">? Help</button>'
            . '<div id="cycles-help-popover" class="popover-menu is-help" hidden>'
            . '<div class="popover-head"><span>How Compliance Cycles Work</span></div>'
            . '<p class="muted-sm">Each Academic Year has one <strong>Part I Host</strong> cycle holding master institutional documents. Other stages in the same AY inherit Part I automatically.</p>'
            . '</div></div>';
        $createCta = $canManage ? '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-open-modal="modal-create-cycle">+ Create New Cycle</button>' : '';

        return LayoutView::render(
            'Compliance Cycles (GP / Renewal / GR)',
            '<div class="page-header"><div><h1>Compliance Cycles Workspace</h1><p class="page-subtitle">Organize CHED-NCR application cycles by Academic Year, manage Part I ownership, and configure carry-forward deliverables.</p></div>'
            . '<div class="header-actions">' . $helpPopover . $createCta . '</div></div>'
            . '<div id="cycles-page-alert" class="alert alert-err mb-md" role="alert" hidden></div>'
            . $kpiHtml . $part1Callout . $filterHtml . $groupsHtml . $manageHtml,
            $session,
            $cycleCtx
        );
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showDashboard(array $session, array $query = []): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $data = (new DashboardService($this->pdo))->getDashboardData((int) $session['officer_id'], $session['roles'] ?? [], $activeCycle);
        $isSteer = (bool) $data['is_steering'];
        $firstName = LayoutView::e(explode(',', (string) $session['full_name'])[0]);

        $helpPopover = '<div class="popover-anchor">'
            . '<button type="button" id="dash-help-btn" class="btn-acts btn-acts-outline" data-popover-btn="dash-help-popover" aria-expanded="false">? Help</button>'
            . '<div id="dash-help-popover" class="popover-menu is-help" hidden>'
            . '<div class="popover-head"><span>Dashboard Quick Guide</span></div>'
            . '<p class="muted-sm">1. Check your Top 3 priority tasks &bull; 2. Click Update Now &bull; 3. Watch readiness % update live across Jan 9 &amp; Jan 27 gates.</p>'
            . '</div></div>';

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Unified Compliance Dashboard</h1>'
            . '<p class="page-subtitle">Real-time CHED-NCR GP readiness across BSCS, BSEMC, and BSIS (Per-Person deliverables &amp; Finalized PDFs).</p></div>'
            . '<div class="header-actions">'
            . $helpPopover
            . '<a class="btn-acts btn-acts-outline" href="/evaluation-tool">Open Evaluation Tool</a>'
            . '<a class="btn-acts btn-acts-primary" href="/tracker">Open Per-Person Tracker</a>'
            . '</div></div>';

        // Top 3 Priority Tasks (.priority-card -> .priority-grid -> .priority-item)
        $prioItems = '';
        foreach ($data['priority_tasks'] as $pt) {
            $did = (int) $pt['deliverable_id'];
            $code = LayoutView::e((string) ($pt['doc_code'] ?: $pt['item_code']));
            $isExec = (string) $pt['task_type'] === 'EXECUTION';
            $typeLabel = $isExec ? 'Admin Execution' : 'Document';
            $statusBadgeCls = (string) $pt['v4_status'] === 'For Review' ? 'badge-warn' : 'badge-err';
            $prioItems .= '<div class="priority-item">'
                . '<div class="priority-item-top"><span class="mono-code">' . $code . '</span>'
                . '<span class="badge-acts ' . $statusBadgeCls . '">' . LayoutView::e((string) $pt['v4_status']) . ' &bull; ' . LayoutView::e((string) $pt['target_gate_date']) . '</span></div>'
                . '<div><strong>' . LayoutView::e((string) $pt['required_artifact']) . '</strong></div>'
                . '<div class="priority-item-foot"><span class="muted-sm">' . $typeLabel . '</span>'
                . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/tracker#d-' . $did . '">Update Now</a></div>'
                . '</div>';
        }
        if ($prioItems === '') {
            $prioItems = '<div class="muted-sm">All your assigned items are Finalized. Great work!</div>';
        }
        $prioCard = '<section class="priority-card" aria-label="Your Top 3 Priority Tasks">'
            . '<div class="priority-head"><h2>Welcome back, ' . $firstName . ' &mdash; Your Top 3 Priority Tasks</h2>'
            . '<span class="badge-acts badge-warn">Jan 9 Gate &bull; Jan 27 Hard-Stop</span></div>'
            . '<div class="priority-grid">' . $prioItems . '</div></section>';

        $deadlines = '<section class="deadline-strip" aria-label="Asia/Manila Deadline Countdowns">'
            . '<div class="deadline-pill-card"><div><div class="deadline-title">Internal QA &amp; Hygiene Freeze Gate</div>'
            . '<div class="deadline-sub">Zero 0-byte PDFs, zero template leaks, 100% For Review &rarr; Finalized parity.</div></div>'
            . '<div class="deadline-count deadline-num-warn">' . (int) $data['days_to_jan9'] . ' Days'
            . '<span class="deadline-sub-date">Jan 9, 2027 &bull; Asia/Manila</span></div></div>'
            . '<div class="deadline-pill-card is-hard"><div><div class="deadline-title">CHED-NCR Hard-Stop Submission</div>'
            . '<div class="deadline-sub">Finalized Read-Only PDFs with CHED RQAT Viewer sharing enabled.</div></div>'
            . '<div class="deadline-count deadline-num-err">' . (int) $data['days_to_jan27'] . ' Days'
            . '<span class="deadline-sub-date">Jan 27, 2027 &bull; Asia/Manila</span></div></div>'
            . '</section>';

        $oa = $data['overseer_attention'];
        $kpiStrip = '<section class="kpi-grid" aria-label="Overall Portfolio Compliance KPIs">'
            . '<div class="kpi-tile"><span class="kpi-label">Overall Portfolio %</span>'
            . '<span class="kpi-value">' . (float) $data['overall_pct'] . '%</span>'
            . '<span class="kpi-note">' . (int) $data['overall_finalized'] . ' / ' . (int) $data['overall_total'] . ' Finalized (Locked PDF)</span>'
            . '<div class="kpi-sub-pills"><span class="badge-acts badge-neutral">Drafting: ' . (int) $data['overall_drafting'] . '</span>'
            . '<span class="badge-acts badge-info">For Review: ' . (int) $data['overall_for_review'] . '</span></div></div>'
            . '<div class="kpi-tile kpi-ok"><span class="kpi-label">Finalized Deliverables</span>'
            . '<span class="kpi-value">' . (int) $data['overall_finalized'] . '</span>'
            . '<span class="kpi-note">Verified &amp; ready for submission</span></div>'
            . '<div class="kpi-tile kpi-warn"><span class="kpi-label">Drafting &amp; For Review</span>'
            . '<span class="kpi-value">' . ((int) $data['overall_drafting'] + (int) $data['overall_for_review']) . '</span>'
            . '<span class="kpi-note">' . (int) $data['overall_drafting'] . ' Drafting &bull; ' . (int) $data['overall_for_review'] . ' For Review</span></div>'
            . '<div class="kpi-tile kpi-err"><span class="kpi-label">Blockers / Due &le; Jan 9</span>'
            . '<span class="kpi-value">' . (int) $oa['blockers'] . '</span>'
            . '<span class="kpi-note">' . (int) $oa['due_jan9'] . ' items due by internal gate</span></div>'
            . '</section>';

        // Program Readiness SVG Donuts
        $donuts = '';
        $strokeColors = ['BSCS' => '#004684', 'BSEMC' => '#d97706', 'BSIS' => '#16a34a'];
        foreach ($data['programs'] as $pCode => $p) {
            $pct = (float) $p['pct'];
            $dash = round($pct * 2.011, 1);
            $stroke = $strokeColors[$pCode] ?? '#004684';
            $donuts .= '<div class="donut-card">'
                . '<svg width="84" height="84" viewBox="0 0 84 84" role="img" aria-label="' . LayoutView::e($pCode) . ' ' . $pct . '% readiness">'
                . '<circle cx="42" cy="42" r="32" fill="none" stroke="#e2e8f0" stroke-width="9" />'
                . '<circle cx="42" cy="42" r="32" fill="none" stroke="' . $stroke . '" stroke-width="9" stroke-dasharray="' . $dash . ' 201.1" stroke-linecap="round" transform="rotate(-90 42 42)" />'
                . '<text x="42" y="46" text-anchor="middle" font-size="14" font-weight="800" fill="#0f172a">' . round($pct) . '%</text>'
                . '</svg>'
                . '<div class="donut-label">' . LayoutView::e($pCode) . '</div>'
                . '<div class="donut-sub">' . (int) $p['complied'] . ' / ' . (int) $p['total'] . ' Complied</div>'
                . '<div class="donut-sub"><a href="/evaluation-tool?program=' . LayoutView::e($pCode) . '">Open Tool &rarr;</a></div>'
                . '</div>';
        }
        $programChartCard = '<div class="panel-card">'
            . '<div class="panel-header"><h2>Program Readiness (BSCS / BSEMC / BSIS)</h2><span class="badge-acts badge-info">3 GP Applications</span></div>'
            . '<div class="panel-body"><div class="prog-donut-grid">' . $donuts . '</div></div></div>';

        $overseerOrBars = '';
        if ($isSteer) {
            $overseerOrBars = '<div class="panel-card">'
                . '<div class="panel-header"><h2>Needs Overseer Attention</h2><a class="btn-acts btn-acts-outline btn-acts-sm" href="/tracker?officer_id=ALL">View All &rarr;</a></div>'
                . '<div class="panel-body"><div class="att-grid">'
                . '<a class="att-box" href="/tracker?officer_id=ALL&amp;status=For+Review"><strong>' . (int) $oa['awaiting_review'] . '</strong><span>Awaiting Review</span></a>'
                . '<a class="att-box" href="/tracker?officer_id=ALL"><strong>' . (int) $oa['blockers'] . '</strong><span>Blockers Flagged</span></a>'
                . '<a class="att-box" href="/tracker?officer_id=ALL"><strong>' . (int) $oa['reassignment_requests'] . '</strong><span>Reassign Requests</span></a>'
                . '<a class="att-box" href="/tracker?officer_id=ALL"><strong>' . (int) $oa['due_jan9'] . '</strong><span>Due &le; Jan 9</span></a>'
                . '</div></div></div>';
        } else {
            $bars = '';
            foreach ($data['programs'] as $pCode => $p) {
                $pct = (float) $p['pct'];
                $fillCls = $pct >= 75 ? 'bar-fill-ok' : ($pct >= 50 ? 'bar-fill-warn' : 'bar-fill-err');
                $bars .= '<div class="bar-row"><span>' . LayoutView::e($pCode) . '</span>'
                    . '<div class="bar-track"><div class="bar-fill ' . $fillCls . '" data-width="' . $pct . '%"></div></div>'
                    . '<span class="bar-pct">' . round($pct) . '%</span></div>';
            }
            $overseerOrBars = '<div class="panel-card">'
                . '<div class="panel-header"><h2>Program Compliance Progress</h2><a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool">View Area Rollup &rarr;</a></div>'
                . '<div class="panel-body"><div class="bar-list">' . $bars . '</div></div></div>';
        }

        $personRows = '';
        foreach ($data['per_person'] as $pp) {
            $pct = (float) $pp['pct'];
            $pOid = (int) $pp['officer_id'];
            $coOwned = (int) ($pp['co_owned_items'] ?? 0);
            $dueJan9 = (int) ($pp['overdue_jan9'] ?? 0);
            $fillCls = $pct >= 75 ? 'progress-fill-ok' : ($pct >= 45 ? 'progress-fill-warn' : 'progress-fill-err');
            $personRows .= '<tr>'
                . '<td><a href="/tracker?officer_id=' . $pOid . '">' . LayoutView::personChip((string) $pp['full_name']) . '</a></td>'
                . '<td class="col-progress"><div class="progress-track" role="progressbar" aria-valuenow="' . $pct . '" aria-valuemin="0" aria-valuemax="100"><div class="progress-fill ' . $fillCls . '" data-width="' . $pct . '%"></div></div></td>'
                . '<td class="num-cell">' . (int) $pp['finalized_items'] . ' / ' . (int) $pp['total_items'] . ' (' . $pct . '%)</td>'
                . '<td class="text-center">' . ($coOwned > 0 ? '<span class="badge-acts badge-neutral">+' . $coOwned . '</span>' : '<span class="muted-sm">&mdash;</span>') . '</td>'
                . '<td class="text-center"><span class="badge-acts badge-info">' . (int) $pp['review_items'] . '</span></td>'
                . '<td class="text-center">' . ($dueJan9 > 0 ? '<span class="badge-acts badge-warn">' . $dueJan9 . '</span>' : '<span class="badge-acts badge-ok">0</span>') . '</td>'
                . '</tr>';
        }

        $feedHtml = '';
        $feedCount = count($data['insights_feed']);
        $feedInitiators = [];
        foreach ($data['insights_feed'] as $idx => $f) {
            $tag = (string) $f['tag'];
            $isResolved = !empty($f['resolved_at']);
            $kind = in_array($tag, ['Blocker / Issue', 'Review Insight'], true) ? 'finding' : ($tag === 'System Audit' ? 'audit' : 'note');
            $tagCls = match ($tag) {
                'Blocker / Issue' => $isResolved ? 'badge-ok' : 'badge-err',
                'Review Insight' => $isResolved ? 'badge-ok' : 'badge-warn',
                'Progress Note' => 'badge-info',
                'Reassignment Request' => 'badge-warn',
                default => 'badge-neutral',
            };
            $tagLabel = $tag . ($isResolved ? ' • Resolved' : '');
            $tsLabel = !empty($f['created_at']) ? date('M j, g:i A', strtotime((string) $f['created_at'])) : '';
            $bodyText = (string) $f['body'];
            $isLong = mb_strlen($bodyText) > 150;
            $isExtra = $idx >= 5;
            $authorId = (int) ($f['officer_id'] ?? 0);
            $authorName = (string) ($f['author_name'] ?: 'System');
            if ($authorId > 0) {
                $feedInitiators[$authorId] = $authorName;
            }

            $feedHtml .= '<div class="insight-item" data-insight-kind="' . $kind . '" data-insight-author-id="' . $authorId . '"' . ($isExtra ? ' data-insight-extra="1" hidden' : '') . '>'
                . '<div class="insight-head"><div><span class="badge-acts ' . $tagCls . '">' . LayoutView::e($tagLabel) . '</span> '
                . '<span class="insight-author">' . LayoutView::e($authorName) . '</span> on '
                . '<a href="' . LayoutView::e((string) $f['target_url']) . '"><span class="mono-code">' . LayoutView::e((string) ($f['doc_code'] ?: $f['item_code'])) . '</span></a></div>'
                . '<span class="insight-time">' . LayoutView::e($tsLabel) . '</span></div>'
                . '<div class="insight-body' . ($isLong ? ' is-clamped' : '') . '">' . LayoutView::e($bodyText) . '</div>'
                . ($isLong ? '<button type="button" class="insight-expand-btn" data-toggle-expand>Show full note</button>' : '')
                . '</div>';
        }
        if ($feedHtml === '') {
            $feedHtml = '<div class="muted-sm">No team insights or audit events yet.</div>';
        }

        asort($feedInitiators);
        $initOpts = '<option value="0">All Initiators</option>';
        foreach ($feedInitiators as $iOid => $iName) {
            $initOpts .= '<option value="' . $iOid . '">' . LayoutView::e($iName) . '</option>';
        }
        $feedFilterBar = $feedCount > 0
            ? '<div class="insights-controls">'
            . '<div class="filter-pills" data-filter-group="dash-insights">'
            . '<button type="button" class="filter-pill is-active" data-filter-val="all">All (' . $feedCount . ')</button>'
            . '<button type="button" class="filter-pill" data-filter-val="finding">Findings</button>'
            . '<button type="button" class="filter-pill" data-filter-val="note">Notes</button>'
            . '<button type="button" class="filter-pill" data-filter-val="audit">Audit</button>'
            . '</div>'
            . '<select class="form-select form-select-sm insights-author-select" data-insight-author-filter aria-label="Filter insights by initiator">' . $initOpts . '</select>'
            . '</div>'
            : '';
        $feedMoreBtn = $feedCount > 5
            ? '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm insight-more-btn" data-toggle-insights-more data-extra-count="' . ($feedCount - 5) . '">Show ' . ($feedCount - 5) . ' more updates</button>'
            : '';

        $bottomGrid = '<section class="bottom-grid" aria-label="Officer Progress and Team Insights">'
            . '<div class="panel-card"><div class="panel-header"><h2>Per-Person Completion &amp; Workload</h2><span class="badge-acts badge-neutral">Live Rollup</span></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th scope="col">Officer</th><th scope="col">Progress</th><th scope="col">Finalized</th><th scope="col" class="text-center">Co-PIC</th><th scope="col" class="text-center">In Review</th><th scope="col" class="text-center">Due &le; Jan 9</th></tr></thead><tbody>'
            . $personRows . '</tbody></table></div></div>'
            . '<div class="panel-card"><div class="panel-header"><h2>Live Team Insights</h2><span class="badge-acts badge-info">Recent Updates</span></div>'
            . '<div class="panel-body">' . $feedFilterBar . '<div class="insights-feed insights-feed-scroll" id="dash-insights-feed">' . $feedHtml . '</div>' . $feedMoreBtn . '</div></div>'
            . '</section>';

        $modeTabs = '<div class="dash-mode-tabs" role="tablist" aria-label="Dashboard KPI Modes">'
            . '<button type="button" id="tab-dash-execution" class="dash-mode-tab is-active" role="tab" aria-selected="true" aria-controls="panel-dash-execution" data-dash-mode-tab="execution">Execution &amp; PIC Workload</button>'
            . '<button type="button" id="tab-dash-programs" class="dash-mode-tab" role="tab" aria-selected="false" aria-controls="panel-dash-programs" data-dash-mode-tab="programs">Program Readiness</button>'
            . ($isSteer ? '<button type="button" id="tab-dash-steering" class="dash-mode-tab" role="tab" aria-selected="false" aria-controls="panel-dash-steering" data-dash-mode-tab="steering">Steering Review &amp; Audit</button>' : '')
            . '</div>';

        $execPanel = '<div id="panel-dash-execution" class="dash-mode-panel" role="tabpanel" aria-labelledby="tab-dash-execution" data-dash-mode-panel="execution">'
            . $prioCard
            . $kpiStrip
            . $bottomGrid
            . '</div>';

        $prs = $data['program_readiness_summary'] ?? [];
        $progKpiStrip = '<section class="kpi-grid" aria-label="Program Readiness Decision Support KPIs">'
            . '<div class="kpi-tile"><span class="kpi-label">Submission-Ready Programs</span>'
            . '<span class="kpi-value">' . (int) ($prs['submission_ready_programs'] ?? 0) . ' / ' . (int) ($prs['total_programs'] ?? count($data['programs'])) . '</span>'
            . '<span class="kpi-note">Part I &amp; Part II 100% Complied</span></div>'
            . '<div class="kpi-tile kpi-info"><span class="kpi-label">Part I Institutional Gate</span>'
            . '<span class="kpi-value">' . (float) ($prs['part1_pct'] ?? 0.0) . '%</span>'
            . '<span class="kpi-note">' . (int) ($prs['part1_complied'] ?? 0) . ' / ' . (int) ($prs['part1_total'] ?? 10) . ' shared sections complied</span></div>'
            . '<div class="kpi-tile kpi-ok"><span class="kpi-label">Physical Binder Readiness</span>'
            . '<span class="kpi-value">' . (float) ($prs['binder_overall_pct'] ?? 0.0) . '%</span>'
            . '<span class="kpi-note">' . (int) ($prs['binder_in_total'] ?? 0) . ' / ' . (int) ($prs['binder_items_total'] ?? 0) . ' exhibits filed in binder</span></div>'
            . '<div class="kpi-tile kpi-err"><span class="kpi-label">Gate-At-Risk Items</span>'
            . '<span class="kpi-value">' . (int) ($prs['at_risk_total'] ?? 0) . '</span>'
            . '<span class="kpi-note">Unfinalized items due &le; internal gate</span></div>'
            . '</section>';

        $matrixRows = '';
        foreach ($data['programs'] as $pCode => $p) {
            $isReady = !empty($p['is_submission_ready']);
            $statusBadge = $isReady
                ? '<span class="badge-acts badge-ok">Submission Ready</span>'
                : (((int) ($p['deliv_at_risk'] ?? 0) > 0) ? '<span class="badge-acts badge-warn">At Gate Risk</span>' : '<span class="badge-acts badge-info">In Progress</span>');
            $matrixRows .= '<tr>'
                . '<td><strong>' . LayoutView::e($pCode) . '</strong></td>'
                . '<td class="num-cell">' . (int) ($p['part1_complied'] ?? 0) . ' / ' . (int) ($p['part1_total'] ?? 0) . ' (' . (float) ($p['part1_pct'] ?? 0.0) . '%)</td>'
                . '<td class="num-cell">' . (int) ($p['part2_complied'] ?? 0) . ' / ' . (int) ($p['part2_total'] ?? 0) . ' (' . (float) ($p['part2_pct'] ?? 0.0) . '%)</td>'
                . '<td class="num-cell">' . (int) ($p['deliv_finalized'] ?? 0) . ' / ' . (int) ($p['deliv_total'] ?? 0) . '</td>'
                . '<td class="text-center"><span class="badge-acts badge-info">' . (int) ($p['deliv_for_review'] ?? 0) . '</span></td>'
                . '<td class="text-center">' . ((int) ($p['deliv_at_risk'] ?? 0) > 0 ? '<span class="badge-acts badge-warn">' . (int) $p['deliv_at_risk'] . '</span>' : '<span class="badge-acts badge-ok">0</span>') . '</td>'
                . '<td class="num-cell">' . (int) ($p['binder_in'] ?? 0) . ' / ' . (int) ($p['binder_total'] ?? 0) . ' (' . (float) ($p['binder_pct'] ?? 0.0) . '%)</td>'
                . '<td class="text-center">' . $statusBadge . '</td>'
                . '<td class="text-center"><a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . LayoutView::e($pCode) . '">Open Tool &rarr;</a></td>'
                . '</tr>';
        }
        $matrixCard = '<div class="panel-card"><div class="panel-header"><h2>Program Go / No-Go Decision Matrix (Part I + Part II + Physical Binder)</h2><span class="badge-acts badge-info">CHED Readiness</span></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr>'
            . '<th scope="col">Program</th><th scope="col">Part I (Inst.)</th><th scope="col">Part II (Prog.)</th><th scope="col">Finalized PDFs</th>'
            . '<th scope="col" class="text-center">In Review</th><th scope="col" class="text-center">At Risk</th><th scope="col">Binder Filed</th>'
            . '<th scope="col" class="text-center">Gate Status</th><th scope="col" class="text-center">Action</th>'
            . '</tr></thead><tbody>' . $matrixRows . '</tbody></table></div></div>';

        $binderRows = '';
        foreach ($data['programs'] as $pCode => $p) {
            $bPct = (float) ($p['binder_pct'] ?? 0.0);
            $bIn = (int) ($p['binder_in'] ?? 0);
            $bTot = (int) ($p['binder_total'] ?? 0);
            $bCls = $bPct >= 75 ? 'bar-fill-ok' : ($bPct >= 40 ? 'bar-fill-warn' : 'bar-fill-err');
            $binderRows .= '<div class="bar-row">'
                . '<a href="/binder-kit/print?program=' . LayoutView::e($pCode) . '"><strong>' . LayoutView::e($pCode) . '</strong></a>'
                . '<div class="bar-track"><div class="bar-fill ' . $bCls . '" data-width="' . $bPct . '%"></div></div>'
                . '<span class="bar-pct">' . $bIn . '/' . $bTot . '</span>'
                . '</div>';
        }
        $binderCard = '<div class="panel-card"><div class="panel-header"><h2>Physical Binder Readiness (In Binder Tracking)</h2><a class="btn-acts btn-acts-outline btn-acts-sm" href="/binder-kit/print?program=BSCS">Open Binder Kit &rarr;</a></div>'
            . '<div class="panel-body"><div class="bar-list">' . $binderRows . '</div></div></div>';

        $progPanel = '<div id="panel-dash-programs" class="dash-mode-panel" role="tabpanel" aria-labelledby="tab-dash-programs" data-dash-mode-panel="programs" hidden>'
            . $progKpiStrip
            . '<section class="charts-grid" aria-label="Program and Attention Charts">' . $programChartCard . $overseerOrBars . '</section>'
            . $matrixCard
            . $binderCard
            . '</div>';

        $steerPanel = '';
        if ($isSteer) {
            $sk = $data['steering_kpis'];
            $gs = $data['gate_sla'];
            $slaPct = (float) ($sk['sla_compliance_pct'] ?? 100.0);
            $resPct = (float) ($sk['resolution_rate_pct'] ?? 100.0);
            $steerKpiStrip = '<section class="kpi-grid" aria-label="Steering Committee Review KPIs">'
                . '<div class="kpi-tile"><span class="kpi-label">Awaiting Review</span>'
                . '<span class="kpi-value">' . (int) ($sk['awaiting_review'] ?? 0) . '</span>'
                . '<span class="kpi-note">' . (int) ($gs['stale_review_48h'] ?? 0) . ' waiting &ge; 48 hours</span></div>'
                . '<div class="kpi-tile ' . ($slaPct >= 90.0 ? 'kpi-ok' : 'kpi-warn') . '"><span class="kpi-label">48h Gate SLA Compliance</span>'
                . '<span class="kpi-value">' . $slaPct . '%</span>'
                . '<span class="kpi-note">For Review items within 48h SLA</span></div>'
                . '<div class="kpi-tile ' . ((int) ($sk['open_insights'] ?? 0) > 0 ? 'kpi-err' : 'kpi-ok') . '"><span class="kpi-label">Findings Resolution Rate</span>'
                . '<span class="kpi-value">' . $resPct . '%</span>'
                . '<span class="kpi-note">' . (int) ($sk['resolved_insights'] ?? 0) . ' resolved &bull; ' . (int) ($sk['open_insights'] ?? 0) . ' open</span></div>'
                . '<div class="kpi-tile ' . ((int) ($sk['reassignment_requests'] ?? 0) > 0 ? 'kpi-warn' : 'kpi-ok') . '"><span class="kpi-label">Pending Reassignments</span>'
                . '<span class="kpi-value">' . (int) ($sk['reassignment_requests'] ?? 0) . '</span>'
                . '<span class="kpi-note">PIC transfer requests awaiting triage</span></div>'
                . '</section>';

            $pqRows = '';
            foreach (($sk['program_review_queue'] ?? []) as $pq) {
                $pCode = (string) ($pq['program_code'] ?? '');
                $pqRows .= '<tr>'
                    . '<td><strong>' . LayoutView::e($pCode) . '</strong></td>'
                    . '<td class="text-center"><span class="badge-acts badge-info">' . (int) ($pq['for_review'] ?? 0) . '</span></td>'
                    . '<td class="text-center">' . ((int) ($pq['open_findings'] ?? 0) > 0 ? '<span class="badge-acts badge-err">' . (int) $pq['open_findings'] . '</span>' : '<span class="badge-acts badge-ok">0</span>') . '</td>'
                    . '<td class="num-cell">' . (int) ($pq['finalized'] ?? 0) . ' / ' . (int) ($pq['total'] ?? 0) . '</td>'
                    . '<td class="text-center">' . ((int) ($pq['at_risk'] ?? 0) > 0 ? '<span class="badge-acts badge-warn">' . (int) $pq['at_risk'] . '</span>' : '<span class="badge-acts badge-ok">0</span>') . '</td>'
                    . '<td class="text-center"><a class="btn-acts btn-acts-outline btn-acts-sm" href="/tracker?officer_id=ALL&amp;program=' . LayoutView::e($pCode) . '&amp;status=For+Review">Triage Queue &rarr;</a></td>'
                    . '</tr>';
            }
            $progQueueCard = '<div class="panel-card"><div class="panel-header"><h2>Program Review &amp; Findings Queue</h2><span class="badge-acts badge-info">By Program</span></div>'
                . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr>'
                . '<th scope="col">Program</th><th scope="col" class="text-center">For Review</th><th scope="col" class="text-center">Open Findings</th>'
                . '<th scope="col">Finalized PDFs</th><th scope="col" class="text-center">Gate At-Risk</th><th scope="col" class="text-center">Action</th>'
                . '</tr></thead><tbody>' . $pqRows . '</tbody></table></div></div>';

            $slaRows = '';
            foreach ($gs['stale_review_list'] as $sr) {
                $hrs = max(0, (int) ($sr['hours_waiting'] ?? 0));
                $waitText = $hrs === 0 ? '&lt; 1h' : ($hrs . 'h');
                $slaBadge = $hrs >= 48 ? '<span class="badge-acts badge-err">' . $hrs . 'h waiting</span>' : '<span class="badge-acts badge-info">' . $waitText . '</span>';
                $slaRows .= '<tr>'
                    . '<td><span class="mono-code">' . LayoutView::e((string) ($sr['doc_code'] ?: $sr['item_code'])) . '</span></td>'
                    . '<td><strong>' . LayoutView::e((string) $sr['required_artifact']) . '</strong><div class="muted-sm">' . LayoutView::e((string) ($sr['lead_name'] ?? 'Unassigned')) . '</div></td>'
                    . '<td class="text-center">' . $slaBadge . '</td>'
                    . '<td class="text-center"><a class="btn-acts btn-acts-outline btn-acts-sm" href="' . LayoutView::e((string) $sr['target_url']) . '">Review &rarr;</a></td>'
                    . '</tr>';
            }
            if ($slaRows === '') {
                $slaRows = '<tr><td colspan="4" class="text-center muted-sm">No deliverables currently awaiting review.</td></tr>';
            }
            $slaCard = '<div class="panel-card"><div class="panel-header"><h2>Gate SLA &amp; Review Bottlenecks</h2><span class="badge-acts badge-warn">Oldest For Review</span></div>'
                . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th>Code</th><th>Deliverable / Lead PIC</th><th class="text-center">Wait Time</th><th class="text-center">Action</th></tr></thead><tbody>'
                . $slaRows . '</tbody></table></div></div>';

            $steerRows = '';
            foreach ($data['steering_activity'] as $sa) {
                $steerRows .= '<tr>'
                    . '<td>' . LayoutView::personChip((string) $sa['full_name']) . '</td>'
                    . '<td class="text-center">' . (int) $sa['review_insights'] . '</td>'
                    . '<td class="text-center">' . (int) $sa['blockers_flagged'] . '</td>'
                    . '<td class="text-center">' . (int) $sa['findings_resolved'] . '</td>'
                    . '<td class="text-center">' . (int) $sa['audit_actions'] . '</td>'
                    . '<td class="text-center"><strong>' . (int) $sa['total_actions'] . '</strong></td>'
                    . '</tr>';
            }
            if ($steerRows === '') {
                $steerRows = '<tr><td colspan="6" class="text-center muted-sm">No Steering Committee activity recorded yet.</td></tr>';
            }
            $steerCard = '<div class="panel-card"><div class="panel-header"><h2>Steering Committee Review &amp; Audit Leaderboard</h2><span class="badge-acts badge-info">By Initiator</span></div>'
                . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th>Officer</th><th class="text-center">Insights</th><th class="text-center">Blockers</th><th class="text-center">Resolved</th><th class="text-center">Audits</th><th class="text-center">Total</th></tr></thead><tbody>'
                . $steerRows . '</tbody></table></div></div>';

            $steerPanel = '<div id="panel-dash-steering" class="dash-mode-panel" role="tabpanel" aria-labelledby="tab-dash-steering" data-dash-mode-panel="steering" hidden>'
                . $steerKpiStrip
                . $progQueueCard
                . '<section class="bottom-grid" aria-label="Gate SLA and Steering Leaderboard">' . $slaCard . $steerCard . '</section>'
                . '</div>';
        }

        $body = $pageHeader
            . $deadlines
            . $modeTabs
            . $execPanel
            . $progPanel
            . $steerPanel;

        return LayoutView::render('Unified Compliance Dashboard', $body, $session, $cycleCtx);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showTracker(array $session, array $query): string
    {
        $this->viewerOfficerId = (int) $session['officer_id'];
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $svc = new TrackerService($this->pdo);
        $data = $svc->listForTracker((int) $session['officer_id'], $session['roles'] ?? [], $query, $activeCycle);
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $helpPopover = '<div class="popover-anchor">'
            . '<button type="button" id="trk-help-btn" class="btn-acts btn-acts-outline" data-popover-btn="trk-help-popover" aria-expanded="false">? Help</button>'
            . '<div id="trk-help-popover" class="popover-menu is-help" hidden>'
            . '<div class="popover-head"><span>Tracker Quick Guide</span></div>'
            . '<p class="muted-sm">1. Filter by your name &bull; 2. Advance each item (Not Started &rarr; Drafting &rarr; For Review &rarr; Finalized) &bull; 3. Print Personal Checklist for offline monitoring.</p>'
            . '</div></div>';

        $printParams = array_filter([
            'officer_id' => $data['active_officer_filter'] !== '' ? (string) $data['active_officer_filter'] : null,
            'program' => trim((string) ($query['program'] ?? '')) ?: null,
            'task_type' => trim((string) ($query['task_type'] ?? '')) ?: null,
            'status' => trim((string) ($query['status'] ?? '')) ?: null,
            'q' => trim((string) ($query['q'] ?? '')) ?: null,
        ], static fn ($v): bool => $v !== null);
        $printHref = '/tracker/print' . ($printParams !== [] ? '?' . http_build_query($printParams) : '');

        $addBtn = $data['is_steering']
            ? '<button type="button" class="btn-acts btn-acts-primary" data-open-modal="modal-add-task">+ Add Requirement / Task</button>'
            : '';

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Per-Person Tracker</h1>'
            . '<p class="page-subtitle">Personal compliance checklist &amp; progress traceability &mdash; changes sync automatically to the Evaluation Tool &amp; Dashboard.</p></div>'
            . '<div class="header-actions">'
            . '<span class="save-indicator" id="save-status" role="status" aria-live="polite">&#10003; Saved &bull; Synced to Evaluation Tool &amp; Dashboard</span>'
            . $helpPopover
            . '<a class="btn-acts btn-acts-outline" href="' . LayoutView::e($printHref) . '">Print / Preview Personal Checklist</a>'
            . $addBtn
            . '</div></div>';

        // Filter bar (.filter-card)
        $officerOpts = '';
        if ($data['is_steering']) {
            $selAll = $data['active_officer_filter'] === 'ALL' ? ' selected' : '';
            $officerOpts .= '<div class="filter-field"><label for="trk-officer">Person</label><select id="trk-officer" name="officer_id"><option value="ALL"' . $selAll . '>All PICs</option>';
            foreach ($data['officers'] as $o) {
                $oid = (string) $o['officer_id'];
                $sel = $data['active_officer_filter'] === $oid ? ' selected' : '';
                $officerOpts .= '<option value="' . $oid . '"' . $sel . '>' . LayoutView::e((string) $o['full_name']) . '</option>';
            }
            $officerOpts .= '</select></div>';
        }

        $curProg = strtoupper((string) ($query['program'] ?? ''));
        $curStat = (string) ($query['status'] ?? '');
        $curType = strtoupper((string) ($query['task_type'] ?? ''));
        $curQ = (string) ($query['q'] ?? '');

        $trkPct = (float) ($data['pct'] ?? 0.0);
        $trkFillCls = $trkPct >= 75 ? 'progress-fill-ok' : ($trkPct >= 40 ? 'progress-fill-warn' : 'progress-fill-err');
        $sc = $data['status_counts'] ?? ['Not Started' => 0, 'Drafting' => 0, 'For Review' => 0, 'Finalized' => 0];
        $earnedPts = number_format((float) ($data['earned_points'] ?? 0.0), 2);
        $trkSyncBar = '<div class="live-sync-strip" role="region" aria-label="Per-Person Weighted Progress">'
            . '<div><strong>Weighted Progress:</strong> <span class="muted-sm">' . $earnedPts . ' / ' . (int) $data['total'] . ' pts &bull; Point System (0 / 0.25 / 0.5 / 1.0)</span>'
            . '<div class="trk-stage-summary mt-xs">'
            . '<span class="badge-acts badge-neutral">Not Started: ' . (int) ($sc['Not Started'] ?? 0) . '</span>'
            . '<span class="badge-acts badge-warn">Drafting: ' . (int) ($sc['Drafting'] ?? 0) . '</span>'
            . '<span class="badge-acts badge-info">For Review: ' . (int) ($sc['For Review'] ?? 0) . '</span>'
            . '<span class="badge-acts badge-ok">Finalized: ' . (int) ($sc['Finalized'] ?? 0) . '</span>'
            . '</div></div>'
            . '<div class="sync-metrics">'
            . '<div class="trk-area-prog"><div class="wb-prog-head"><span>Overall</span><span class="num-cell">' . $trkPct . '%</span></div>'
            . '<div class="progress-track"><div class="progress-fill ' . $trkFillCls . '" data-width="' . $trkPct . '%"></div></div></div>'
            . '</div></div>';

        $trkProgOpts = [];
        foreach ((new EvaluationService($this->pdo))->listProgramsForCycle($activeCycle) as $p) {
            $trkProgOpts[$p] = $p;
        }
        $filterBar = $trkSyncBar . '<form method="get" action="/tracker" class="filter-card" data-auto-submit="1">'
            . $officerOpts
            . '<div class="filter-field"><label for="trk-prog">Program</label><select id="trk-prog" name="program"><option value="">All</option>'
            . $this->optList($trkProgOpts, $curProg)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-type">Task Type</label><select id="trk-type" name="task_type"><option value="">All</option>'
            . $this->optList(['DOCUMENT' => 'Documentary (DOC)', 'EXECUTION' => 'Admin Execution (TSK)'], $curType)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-stat">Status</label><select id="trk-stat" name="status"><option value="">All</option>'
            . $this->optList(['Not Started' => 'Not Started', 'Drafting' => 'Drafting', 'For Review' => 'For Review', 'Finalized' => 'Finalized'], $curStat)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-q">Search</label><input id="trk-q" type="search" name="q" value="' . LayoutView::e($curQ) . '" placeholder="Doc/Task code or keyword"></div>'
            . '<div class="filter-actions row-actions-wrap">'
            . '<button type="submit" class="btn-acts btn-acts-outline">Apply Filter</button>'
            . '<a href="/tracker" class="btn-acts btn-acts-outline">Reset</a>'
            . '<button type="button" class="btn-acts btn-acts-outline" id="trk-collapse-all" data-collapsed="0">Collapse All</button>'
            . '</div>'
            . '</form>';

        // Unified Stitch V4 .sheet-table with Part -> Area -> Criteria -> Requirements collapsible group rows
        $tbodyHtml = '';
        $partJumps = [];
        foreach ($data['parts'] as $pKey => $part) {
            if ($part['areas'] === []) {
                continue;
            }
            $partSlug = strtolower((string) $pKey);
            $partCount = 0;
            foreach ($part['areas'] as $a) {
                $partCount += count($a['items']);
            }
            $partJumps[] = '<a class="part-jump-pill" href="#trk-part-' . $partSlug . '">' . LayoutView::e((string) $part['label']) . ' <span class="nav-pill">' . $partCount . '</span></a>';
            $tbodyHtml .= '<tr id="trk-part-' . $partSlug . '" class="group-part-row" data-group-part="' . $partSlug . '"><td colspan="6"><div class="group-row-flex">'
                . '<button type="button" class="group-toggle-btn" data-toggle-part="' . $partSlug . '" aria-expanded="true">&#9662; ' . LayoutView::e((string) $part['label']) . '</button>'
                . '<span class="badge-acts badge-info">' . $partCount . ' Assigned Items</span>'
                . '</div></td></tr>';

            foreach ($part['areas'] as $area) {
                $totalA = count($area['items']);
                $finA = (int) $area['finalized'];
                $ptsA = 0.0;
                foreach ($area['items'] as $ai) {
                    $ptsA += TrackerService::statusPoints((string) ($ai['v4_status'] ?? 'Not Started'));
                }
                $pctA = $totalA > 0 ? round(($ptsA / $totalA) * 100, 1) : 0.0;
                $fillClsA = $pctA >= 75 ? 'progress-fill-ok' : ($pctA >= 40 ? 'progress-fill-warn' : 'progress-fill-err');
                $wbUrl = '/criterion?program=' . rawurlencode((string) $area['program_code']) . '&section_id=' . (int) $area['section_id'] . '&source=tracker';
                $areaSlug = $partSlug . '-s' . (int) $area['section_id'] . '-' . preg_replace('/[^a-z0-9]/', '', strtolower((string) $area['section_code']));

                $tbodyHtml .= '<tr class="group-area-row" data-group-part="' . $partSlug . '" data-group-area="' . $areaSlug . '"><td colspan="6"><div class="group-row-flex">'
                    . '<button type="button" class="group-area-btn" data-toggle-area="' . $areaSlug . '" aria-expanded="true">&#9662; ' . LayoutView::e((string) $area['section_code']) . ' &mdash; ' . LayoutView::e((string) $area['title']) . '</button>'
                    . '<div class="row-actions-wrap">'
                    . '<div class="trk-area-prog">'
                    . '<div class="wb-prog-head"><span>' . $finA . ' / ' . $totalA . ' Finalized</span><span class="num-cell">' . $pctA . '%</span></div>'
                    . '<div class="progress-track"><div class="progress-fill ' . $fillClsA . '" data-width="' . $pctA . '%"></div></div>'
                    . '</div>'
                    . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="' . LayoutView::e($wbUrl) . '">Open Workbench</a>'
                    . '</div></div></td></tr>';

                foreach ($area['items'] as $r) {
                    $tbodyHtml .= $this->renderDeliverableRow($r, (bool) $data['is_steering'], false, $partSlug, $areaSlug, true);
                }
            }
        }
        $jumpBar = count($partJumps) > 1
            ? '<nav class="part-jump-bar" aria-label="Jump to CHED Part"><span class="part-jump-lbl">Jump to:</span>' . implode('', $partJumps) . '</nav>'
            : '';
        $treeHtml = $tbodyHtml !== ''
            ? $jumpBar . '<section class="panel-card" aria-label="Per-Person Deliverable Sheet"><div class="table-responsive-wrap">'
            . '<table class="sheet-table" id="tracker-sheet"><thead><tr><th scope="col">ID &amp; Type</th><th scope="col">Deliverable &amp; Criterion</th><th scope="col">Status</th><th scope="col">Lead PIC</th><th scope="col">Files / Proof</th><th scope="col">Actions</th></tr></thead>'
            . '<tbody>' . $tbodyHtml . '</tbody></table></div></section>'
            : '<div class="panel-card"><div class="panel-body muted-sm">No matching requirements or tasks found.</div></div>';

        $totalT = (int) $data['total'];
        $finT = (int) $data['finalized'];
        $remT = max(0, $totalT - $finT);
        // Top 3 Priority Tasks (.priority-card) matching Stitch V4 tracker-v4.html
        $prioHtml = '';
        foreach ($data['priority_tasks'] as $pt) {
            $pCode = LayoutView::e((string) ($pt['doc_code'] ?: $pt['item_code']));
            $pStat = (string) $pt['v4_status'];
            $pCls = $pStat === 'Not Started' ? 'badge-err' : ($pStat === 'For Review' ? 'badge-info' : 'badge-warn');
            $pTypeLbl = (string) ($pt['task_type'] ?? 'DOCUMENT') === 'EXECUTION' ? 'Admin Task' : 'Document';
            $pPayload = LayoutView::e(json_encode([
                'deliverable_id' => (int) $pt['deliverable_id'],
                'row_version' => (int) $pt['row_version'],
                'task_type' => (string) ($pt['task_type'] ?? 'DOCUMENT'),
                'v4_status' => $pStat,
                'lead_officer_id' => (int) $pt['lead_officer_id'],
                'for_review_url' => (string) ($pt['for_review_url'] ?? ''),
                'finalized_url' => (string) ($pt['finalized_url'] ?? ''),
                'completion_note' => (string) ($pt['completion_note'] ?? ''),
                'title' => (string) $pt['required_artifact'],
            ], JSON_THROW_ON_ERROR));
            $prioHtml .= '<div class="priority-item">'
                . '<div class="priority-item-top"><span class="mono-code">' . $pCode . '</span>'
                . '<span class="badge-acts ' . $pCls . '">' . LayoutView::e($pStat) . ' &bull; ' . LayoutView::e((string) $pt['target_gate_date']) . '</span></div>'
                . '<div class="priority-item-title">' . LayoutView::e((string) $pt['required_artifact']) . '</div>'
                . '<div class="priority-item-foot"><span class="muted-sm">' . $pTypeLbl . '</span>'
                . '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-edit-row="' . $pPayload . '">Update Now</button></div>'
                . '</div>';
        }
        $prioCard = $prioHtml !== ''
            ? '<section class="priority-card" aria-label="Your Top 3 Priority Tasks">'
            . '<div class="priority-head"><h2>Your Top 3 Priority Tasks</h2>'
            . '<span class="badge-acts badge-warn">Jan 9 Gate &bull; Jan 27 Hard-Stop</span></div>'
            . '<div class="priority-grid">' . $prioHtml . '</div></section>'
            : '';

        $modals = $this->renderSharedModals($csrf, $data['officers'], (bool) $data['is_steering']);
        $body = $pageHeader
            . $filterBar
            . $treeHtml
            . $modals;

        return LayoutView::render('Per-Person Tracker', $body, $session, $cycleCtx);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showEvaluationTool(array $session, array $query): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $svc = new EvaluationService($this->pdo);
        $allowedProgs = $svc->listProgramsForCycle($activeCycle);
        $prog = strtoupper((string) ($query['program'] ?? ($allowedProgs[0] ?? 'BSCS')));
        $isSteering = \App\Security\Rbac::isSteeringCommittee($session['roles'] ?? []);
        $this->viewerOfficerId = (int) $session['officer_id'];
        $showArchived = $isSteering && (($query['show_archived'] ?? '') === '1');
        $tree = $svc->getProgramEvaluationTree($prog, $showArchived, $activeCycle);

        $helpPopover = '<div class="popover-anchor">'
            . '<button type="button" id="eval-help-btn" class="btn-acts btn-acts-outline" data-popover-btn="eval-help-popover" aria-expanded="false">? Help</button>'
            . '<div id="eval-help-popover" class="popover-menu is-help" hidden>'
            . '<div class="popover-head"><span>Evaluation Tool Guide</span></div>'
            . '<p class="muted-sm">1. Pick a program tab &bull; 2. Expand requirements or click Open Workbench &bull; 3. Use Print / Preview anytime.</p>'
            . '</div></div>';

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Per-Program Evaluation Tool Tracker</h1>'
            . '<p class="page-subtitle">Weighted point-system % rollups (Not Started 0 &bull; Drafting 0.25 &bull; For Review 0.5 &bull; Finalized 1.0) with workbench sync.</p></div>'
            . '<div class="header-actions">'
            . $helpPopover
            . '<a class="btn-acts btn-acts-outline" href="/binder-kit/print?program=' . LayoutView::e((string) $tree['program_code']) . '">Physical Binder Kit</a>'
            . '<a class="btn-acts btn-acts-primary" href="/instrument/print?program=' . LayoutView::e((string) $tree['program_code']) . '">Print / Preview</a>'
            . '</div></div>';

        // Program tabs matching Stitch V4 .prog-tabs / .prog-btn-group / .prog-tab-btn
        $progPcts = [];
        foreach ($allowedProgs as $p) {
            $pTree = $p === $tree['program_code'] ? $tree : $svc->getProgramEvaluationTree($p, false, $activeCycle);
            $progPcts[$p] = (float) $pTree['program_pct'];
        }
        $tabs = '<div class="prog-tabs" role="region" aria-label="Program Selector"><div class="prog-btn-group" role="tablist" aria-label="Select Degree Program">';
        foreach ($allowedProgs as $p) {
            $cls = $p === $tree['program_code'] ? 'prog-tab-btn is-active' : 'prog-tab-btn';
            $tabs .= '<a class="' . $cls . '" href="/evaluation-tool?program=' . $p . '">' . $p . ' (' . $progPcts[$p] . '%)</a>';
        }
        $tabs .= '</div><span class="muted-sm">Auto-rolled up from <a href="/tracker">Per-Person Tracker</a></span></div>';

        $syncStrip = '<div class="live-sync-strip" role="region" aria-label="Bidirectional Live Sync Status">'
            . '<div><strong>Bidirectional Sync Active:</strong> <span class="muted-sm">Linked with <a href="/tracker">Per-Person Tracker</a> &amp; <a href="/">Unified Dashboard</a></span></div>'
            . '<div class="sync-metrics">'
            . '<span class="sync-pill-box">' . LayoutView::e((string) $tree['program_code']) . ' Compliance: <strong>' . (float) $tree['program_pct'] . '%</strong></span>'
            . '<span class="sync-pill-box">Complied Criteria: <strong>' . (int) $tree['complied_criteria'] . ' / ' . (int) $tree['total_criteria'] . '</strong></span>'
            . '<span class="saved-check">&#10003; Saved</span>'
            . '</div></div>';

        $delivsBySec = $tree['deliverables_by_section'] ?? [];
        $trackerSvc = new TrackerService($this->pdo);
        $officers = $trackerSvc->listActiveOfficers();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $tbodyHtml = '';
        foreach ($tree['parts'] as $pKey => $part) {
            $partSlug = strtolower((string) $pKey);
            $tbodyHtml .= '<tr class="part-section-row"><td colspan="6"><div class="part-section-flex">'
                . '<button type="button" class="part-toggle-btn" data-part-toggle="' . $partSlug . '" aria-expanded="true">&#9662; ' . LayoutView::e((string) $part['label']) . '</button>'
                . '<div class="row-actions-wrap"><span class="badge-acts badge-info">' . (int) $part['complied'] . ' / ' . (int) $part['total'] . ' Complied (' . (float) $part['pct'] . '%)</span></div>'
                . '</div></td></tr>';

            foreach ($part['rows'] as $row) {
                $sid = (int) $row['section_id'];
                $wbUrl = '/criterion?program=' . rawurlencode((string) $tree['program_code']) . '&section_id=' . $sid . '&source=evaluation';
                $statusCls = match ((string) $row['status']) {
                    'COMPLIED' => 'badge-ok',
                    'IN_PROGRESS' => 'badge-warn',
                    'NOT_COMPLIED' => 'badge-err',
                    default => 'badge-neutral',
                };
                $rowBgCls = match ((string) $row['status']) {
                    'COMPLIED' => ' class="row-complied"',
                    'IN_PROGRESS' => ' class="row-warn"',
                    'NOT_COMPLIED' => ' class="row-not-complied"',
                    default => '',
                };
                $totL = (int) $row['total_links'];
                $finL = (int) $row['finalized_links'];
                $pctL = (float) ($row['pct'] ?? 0.0);
                $fillCls = $pctL >= 75 ? 'progress-fill-ok' : ($pctL >= 40 ? 'progress-fill-warn' : 'progress-fill-err');
                $calcTag = (int) $row['is_auto_calculated'] === 1 ? 'Auto-rollup' : 'Standalone';
                $subCounts = (int) $row['drafting_links'] . ' Drafting &middot; ' . (int) $row['review_links'] . ' For Review';

                $expandBtn = $totL > 0
                    ? '<button type="button" class="crit-expand-btn" data-crit-expand="crit-' . $sid . '" aria-expanded="false">&#9656; ' . $totL . ' Requirements</button>'
                    : '';
                $editCritBtn = '';
                if ($isSteering) {
                    $secPayload = LayoutView::e(json_encode([
                        'section_id' => $sid,
                        'part_type' => (string) ($row['part_type'] ?? $pKey),
                        'section_code' => (string) $row['section_code'],
                        'title' => (string) $row['title'],
                    ], JSON_THROW_ON_ERROR));
                    $editCritBtn = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-edit-section="' . $secPayload . '">Edit Criterion</button>';
                }

                $tbodyHtml .= '<tr data-part="' . $partSlug . '"' . $rowBgCls . '>'
                    . '<td><span class="mono-code">' . LayoutView::e((string) $row['section_code']) . '</span></td>'
                    . '<td><strong>' . LayoutView::e((string) $row['title']) . '</strong><div class="muted-sm">' . LayoutView::e((string) $row['governing_basis']) . '</div>'
                    . '<div class="row-actions-wrap mt-xs">' . $expandBtn . $editCritBtn . '</div></td>'
                    . '<td><span class="badge-acts ' . $statusCls . '">' . LayoutView::e((string) $row['display_status']) . '</span><div class="sub-counts">' . $calcTag . '</div></td>'
                    . '<td class="num-cell">' . $finL . ' / ' . $totL . '</td>'
                    . '<td><div class="wb-prog-head"><span>Weighted Progress</span><span class="num-cell">' . $pctL . '%</span></div>'
                    . '<div class="progress-track"><div class="progress-fill ' . $fillCls . '" data-width="' . $pctL . '%"></div></div>'
                    . '<div class="sub-counts">' . $subCounts . '</div></td>'
                    . '<td><a class="btn-acts btn-acts-outline btn-acts-sm" href="' . LayoutView::e($wbUrl) . '">Open Workbench &rarr;</a></td>'
                    . '</tr>';

                $linkedRows = $delivsBySec[$sid] ?? [];
                if ($linkedRows !== []) {
                    $nestedBody = '';
                    foreach ($linkedRows as $lr) {
                        $nestedBody .= $this->renderDeliverableRow($lr, $isSteering, true, '', '', true, $sid, '', (string) $tree['program_code']);
                    }
                    $tbodyHtml .= '<tr class="nested-req-row" id="crit-' . $sid . '" data-part="' . $partSlug . '" hidden>'
                        . '<td colspan="6"><div class="nested-req-wrap"><div class="nested-req-head">'
                        . '<strong>Expanded ' . LayoutView::e((string) $row['section_code']) . ' &mdash; Documentary &amp; Execution Requirements</strong>'
                        . '<span class="badge-acts badge-info">Synced with Per-Person Tracker</span></div>'
                        . '<table class="nested-table"><thead><tr><th scope="col">ID &amp; Type</th><th scope="col">Requirement (Document / Execution)</th><th scope="col">Status</th><th scope="col">Lead PIC</th><th scope="col">Files / Proof</th><th scope="col">Actions</th></tr></thead>'
                        . '<tbody>' . $nestedBody . '</tbody></table></div></td></tr>';
                }
            }
        }

        $archToggle = $isSteering
            ? '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . rawurlencode((string) $tree['program_code']) . ($showArchived ? '' : '&amp;show_archived=1') . '">' . ($showArchived ? 'Hide Archived' : 'Show Archived') . '</a>'
            : '';
        $unifiedCard = '<section class="panel-card" aria-label="Evaluation Area Rollup Table">'
            . '<div class="panel-header"><h2>' . LayoutView::e((string) $tree['program_code']) . ' &mdash; CHED Evaluation Instrument Rollup</h2>'
            . '<div class="row-actions-wrap">' . $archToggle . '<span class="badge-acts badge-info">Point System (0/0.25/0.5/1.0) &bull; Bidirectional</span></div></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th scope="col">Code</th><th scope="col">Evaluation Section &amp; CMO Basis</th><th scope="col">Status</th><th scope="col">Finalized</th><th scope="col">Weighted % &amp; Pipeline</th><th scope="col">Workbench</th></tr></thead>'
            . '<tbody>' . $tbodyHtml . '</tbody></table></div></section>';

        $modals = $this->renderSharedModals($csrf, $officers, $isSteering, (string) $tree['program_code'], 0);
        return LayoutView::render('Per-Program Evaluation Tool', $pageHeader . $syncStrip . $tabs . $unifiedCard . $modals, $session, $cycleCtx);
    }

    /**
     * Unified Area Focus Workbench (/criterion).
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showCriterionWorkbench(array $session, array $query): string
    {
        $cycleCtx = $this->cycleContext($session, $query);
        $activeCycle = $cycleCtx['active'];
        $prog = strtoupper((string) ($query['program'] ?? 'BSCS'));
        $secId = (int) ($query['section_id'] ?? 1);
        $source = (string) ($query['source'] ?? 'evaluation');
        $showArchived = \App\Security\Rbac::isSteeringCommittee($session['roles'] ?? []) && (($query['show_archived'] ?? '') === '1');
        $wb = (new EvaluationService($this->pdo))->getCriterionWorkbench($prog, $secId, (int) $session['officer_id'], $session['roles'] ?? [], $source, $showArchived, $activeCycle);
        $this->viewerOfficerId = (int) $session['officer_id'];
        $csrf = LayoutView::e((string) $session['csrf_token']);
        $crit = $wb['criterion'];

        $backHref = $wb['source'] === 'tracker' ? '/tracker' : '/evaluation-tool?program=' . rawurlencode($wb['program_code']);
        $prevLink = ($wb['prev_section_id'] ?? null) !== null
            ? '<a class="btn-acts btn-acts-outline" href="/criterion?program=' . rawurlencode($wb['program_code']) . '&amp;section_id=' . (int) $wb['prev_section_id'] . '&amp;source=' . LayoutView::e($wb['source']) . '">&larr; Prev Area</a>'
            : '<button type="button" class="btn-acts btn-acts-outline" disabled aria-disabled="true">&larr; Prev Area</button>';
        $nextLink = $wb['next_section_id'] !== null
            ? '<a class="btn-acts btn-acts-outline" href="/criterion?program=' . rawurlencode($wb['program_code']) . '&amp;section_id=' . (int) $wb['next_section_id'] . '&amp;source=' . LayoutView::e($wb['source']) . '">Next Area &rarr;</a>'
            : '<button type="button" class="btn-acts btn-acts-outline" disabled aria-disabled="true">Next Area &rarr;</button>';
        $addTaskBtn = $wb['is_steering']
            ? '<button type="button" class="btn-acts btn-acts-primary" data-open-modal="modal-add-task">+ Add / Link Task</button>'
            : '';
        $editCritBtn = '';
        $archToggle = '';
        if ($wb['is_steering']) {
            $secPayload = LayoutView::e(json_encode([
                'section_id' => (int) $crit['section_id'],
                'part_type' => (string) $crit['part_type'],
                'section_code' => (string) $crit['section_code'],
                'title' => (string) $crit['title'],
            ], JSON_THROW_ON_ERROR));
            $editCritBtn = '<button type="button" class="btn-acts btn-acts-outline" data-edit-section="' . $secPayload . '">Edit Criterion</button>';
            $archToggle = '<a class="btn-acts btn-acts-outline" href="/criterion?program=' . rawurlencode($wb['program_code']) . '&amp;section_id=' . (int) $crit['section_id'] . '&amp;source=' . LayoutView::e($wb['source']) . ($showArchived ? '' : '&amp;show_archived=1') . '">' . ($showArchived ? 'Hide Archived' : 'Show Archived') . '</a>';
        }

        $breadcrumb = '<nav class="breadcrumb-bar" aria-label="Breadcrumb">'
            . '<a href="/evaluation-tool?program=' . rawurlencode($wb['program_code']) . '">' . LayoutView::e($wb['program_code']) . '</a>'
            . '<span class="breadcrumb-sep" aria-hidden="true">&gt;</span>'
            . '<span>' . LayoutView::e((string) $crit['part_type']) . '</span>'
            . '<span class="breadcrumb-sep" aria-hidden="true">&gt;</span>'
            . '<span class="breadcrumb-current">' . LayoutView::e((string) $crit['section_code']) . ': ' . LayoutView::e((string) $crit['title']) . '</span>'
            . '</nav>';

        $header = '<div class="page-header">'
            . '<div><h1>Unified Area Focus Workbench &mdash; ' . LayoutView::e((string) $crit['title']) . '</h1>'
            . '<p class="page-subtitle">Shared workbench for Per-Person Tracker and Per-Program Evaluation Tool &mdash; updates, reassignments, and Steering Committee findings.</p></div>'
            . '<div class="header-actions">'
            . '<a class="btn-acts btn-acts-outline" href="' . LayoutView::e($backHref) . '">&larr; Back</a>'
            . $prevLink . $nextLink . $archToggle . $editCritBtn . $addTaskBtn
            . '</div></div>';

        $revCnt = 0;
        $drfCnt = 0;
        foreach ($wb['tasks'] as $t) {
            if ((string) $t['v4_status'] === 'For Review') {
                $revCnt++;
            } elseif ((string) $t['v4_status'] === 'Drafting') {
                $drfCnt++;
            }
        }
        $critBadgeCls = (string) $crit['status'] === 'COMPLIED' ? 'badge-ok' : ((string) $crit['status'] === 'IN_PROGRESS' ? 'badge-warn' : 'badge-neutral');

        $hero = '<section class="criterion-hero-grid" aria-label="CHED Rule Summary and Live Progress">'
            . '<div class="panel-card rule-summary-card"><div class="panel-header"><h2>Plain-English CHED Rule Summary</h2>'
            . '<span class="badge-acts badge-info">' . LayoutView::e($wb['program_code']) . ' &bull; ' . LayoutView::e((string) $crit['section_code']) . '</span></div>'
            . '<div class="panel-body"><ul class="rule-points">'
            . '<li><strong>Governing Basis:</strong> ' . LayoutView::e((string) $crit['governing_basis']) . '</li>'
            . '<li><strong>Completion Rule:</strong> Criteria mark <em>Complied</em> automatically once all linked documents have valid Final PDFs and all admin tasks are done.</li>'
            . '</ul></div></div>'
            . '<div class="panel-card progress-summary-card"><div class="panel-header"><h2>Live Area Progress</h2><span id="cw-save-pill" class="saved-check">&#10003; Synced</span></div>'
            . '<div class="panel-body wb-body-stack">'
            . '<div class="wb-prog-head">'
            . '<span class="progress-big-num">' . (int) $wb['task_finalized'] . ' / ' . (int) $wb['task_total'] . ' Finalized (' . (float) $wb['task_pct'] . '%)</span>'
            . '<span class="badge-acts ' . $critBadgeCls . '">' . LayoutView::e((string) $crit['status']) . '</span></div>'
            . '<div class="progress-track" role="progressbar" aria-valuenow="' . (float) $wb['task_pct'] . '" aria-valuemin="0" aria-valuemax="100">'
            . '<div class="progress-fill" data-width="' . (float) $wb['task_pct'] . '%"></div></div>'
            . '<div class="row-actions-wrap">'
            . '<span class="badge-acts badge-ok">' . (int) $wb['task_finalized'] . ' Finalized</span>'
            . '<span class="badge-acts badge-info">' . $revCnt . ' For Review</span>'
            . '<span class="badge-acts badge-neutral">' . $drfCnt . ' Drafting</span>'
            . '</div></div></div></section>';

        $findingsByDeliv = $wb['findings_by_deliverable'] ?? [];
        $commentsByDeliv = $wb['comments_by_deliverable'] ?? [];
        $taskRows = '';
        foreach ($wb['tasks'] as $t) {
            $did = (int) $t['deliverable_id'];
            $dFindings = $findingsByDeliv[$did] ?? [];
            $dComments = $commentsByDeliv[$did] ?? [];
            $dOpenF = 0;
            $dResF = 0;
            $dArchF = 0;
            $dFindingsHtml = '';
            foreach ($dFindings as $fn) {
                if (!empty($fn['archived_at'])) {
                    $dArchF++;
                } elseif (empty($fn['resolved_at'])) {
                    $dOpenF++;
                } else {
                    $dResF++;
                }
                $dFindingsHtml .= $this->renderFindingCard($fn, (bool) $wb['is_steering'], true);
            }
            if ($dFindingsHtml === '') {
                $dFindingsHtml = '<div class="muted-sm">No Steering Committee findings recorded for this requirement.</div>';
            }
            $dCommHtml = '';
            $dNoteC = 0;
            $dAuditC = 0;
            foreach ($dComments as $cm) {
                if ((string) $cm['tag'] === 'System Audit') {
                    $dAuditC++;
                } else {
                    $dNoteC++;
                }
                $dCommHtml .= $this->renderCommentCard($cm, true);
            }
            if ($dCommHtml === '') {
                $dCommHtml = '<div class="muted-sm">No comments or audit entries for this requirement yet.</div>';
            }

            $totF = count($dFindings);
            $totC = count($dComments);
            $dFindingFilter = $totF > 0
                ? '<div class="filter-pills" data-filter-group="deliv-findings" data-filter-target="deliv-findings-' . $did . '">'
                . '<button type="button" class="filter-pill is-active" data-filter-val="open">Open (' . $dOpenF . ')</button>'
                . '<button type="button" class="filter-pill" data-filter-val="resolved">Resolved (' . $dResF . ')</button>'
                . ($dArchF > 0 ? '<button type="button" class="filter-pill" data-filter-val="archived">Archived (' . $dArchF . ')</button>' : '')
                . '<button type="button" class="filter-pill" data-filter-val="all">All (' . $totF . ')</button>'
                . '</div>'
                : '';
            $dCommFilter = $totC > 0
                ? '<div class="filter-pills" data-filter-group="deliv-comments" data-filter-target="deliv-comments-' . $did . '">'
                . '<button type="button" class="filter-pill is-active" data-filter-val="note">Notes (' . $dNoteC . ')</button>'
                . '<button type="button" class="filter-pill" data-filter-val="audit">Audit (' . $dAuditC . ')</button>'
                . '<button type="button" class="filter-pill" data-filter-val="all">All (' . $totC . ')</button>'
                . '</div>'
                : '';

            $expandBtn = '<button type="button" class="crit-expand-btn" data-crit-expand="deliv-ctx-' . $did . '" aria-expanded="false">'
                . '&#9656; Findings (' . $totF . ') &middot; Notes (' . $dNoteC . ')</button>';

            $taskRows .= $this->renderDeliverableRow($t, (bool) $wb['is_steering'], true, '', '', true, (int) $crit['section_id'], $expandBtn, (string) $wb['program_code']);

            $tCode = (string) ($t['doc_code'] ?: $t['item_code']);
            $inlineComposer = '<form class="comment-form comment-form-v4 mt-sm" data-api-form="/api/tracker/comment">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="deliverable_id" value="' . $did . '">'
                . '<input type="hidden" name="tag" value="Progress Note">'
                . '<textarea name="body" rows="2" placeholder="Add a progress note for ' . LayoutView::e($tCode) . '..." required></textarea>'
                . '<button type="submit" class="btn-acts btn-acts-primary btn-acts-sm comment-submit-btn">Post Progress Note</button>'
                . '</form>';

            $taskRows .= '<tr class="nested-req-row" id="deliv-ctx-' . $did . '" data-cw-child-of="' . $did . '" hidden>'
                . '<td colspan="6"><div class="nested-req-wrap">'
                . '<div class="nested-req-head">'
                . '<strong>' . LayoutView::e($tCode) . ' &mdash; Attached Findings &amp; Activity Stream</strong>'
                . '<span class="badge-acts ' . ($dOpenF > 0 ? 'badge-warn' : 'badge-info') . '">' . $dOpenF . ' Open Findings &bull; ' . $totC . ' Notes</span>'
                . '</div>'
                . '<div class="nested-deliv-grid">'
                . '<div class="nested-deliv-col"><h3>Pinned Steering Committee Findings</h3>' . $dFindingFilter . '<div class="insights-feed insights-feed-scroll" id="deliv-findings-' . $did . '">' . $dFindingsHtml . '</div></div>'
                . '<div class="nested-deliv-col"><h3>Comments &amp; Activity Stream</h3>' . $dCommFilter . '<div class="insights-feed insights-feed-scroll" id="deliv-comments-' . $did . '">' . $dCommHtml . '</div>' . $inlineComposer . '</div>'
                . '</div></div></td></tr>';
        }
        if ($taskRows === '') {
            $taskRows = '<tr><td colspan="6" class="muted-sm">No tasks linked to this Area yet.</td></tr>';
        }

        $addFindingBtn = ($wb['is_steering'] && $wb['tasks'] !== [])
            ? '<button type="button" class="btn-acts btn-acts-outline" data-open-modal="modal-add-finding">+ Add Finding</button>'
            : '';

        $leftCol = '<section class="panel-card" aria-label="Focused Area Tracker">'
            . '<div class="panel-header"><h2>Focused Area Tracker</h2><div class="row-actions-wrap">' . $addFindingBtn . '</div></div>'
            . '<div class="toolbar-strip"><div class="filter-pills" role="group" aria-label="Filter by Task Type">'
            . '<button type="button" class="filter-pill-btn is-active" data-cw-filter="ALL">All (' . count($wb['tasks']) . ')</button>'
            . '<button type="button" class="filter-pill-btn" data-cw-filter="DOCUMENT">Documents (DOC)</button>'
            . '<button type="button" class="filter-pill-btn" data-cw-filter="EXECUTION">Admin Tasks (TSK)</button>'
            . '</div></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th scope="col">ID &amp; Type</th><th scope="col">Document / Execution Task</th><th scope="col">Status</th><th scope="col">Lead PIC &amp; Reassignment</th><th scope="col">Working Folder &amp; Final PDF</th><th scope="col">Actions</th></tr></thead><tbody>'
            . $taskRows . '</tbody></table></div></section>';

        $obsEditBtn = $wb['is_steering']
            ? '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-open-modal="modal-obs">Edit Observations</button>'
            : '';

        $obsCard = '<section class="panel-card mt-md"><div class="panel-header"><h2>Evaluator Observations</h2>' . $obsEditBtn . '</div>'
            . '<div class="panel-body"><p class="wb-obs-text">' . LayoutView::e((string) ($crit['evidence_notes'] ?: 'No observations recorded yet.')) . '</p></div></section>';

        $taskOptions = '';
        foreach ($wb['tasks'] as $t) {
            $tCode = (string) ($t['doc_code'] ?: $t['item_code']);
            $tTitle = mb_strimwidth((string) ($t['required_artifact'] ?? ''), 0, 52, '...');
            $taskOptions .= '<option value="' . (int) $t['deliverable_id'] . '">' . LayoutView::e($tCode . ($tTitle !== '' ? ' — ' . $tTitle : '')) . '</option>';
        }

        $obsModal = $this->wrapWizardModal(
            'modal-obs',
            'Edit Evaluator Observations',
            'CHED Criterion Evaluation Notes',
            'Record objective findings, verified strengths, or compliance gaps observed for this CHED criterion. These observations also appear in the exported CHED Evaluation Instrument.',
            '/api/evaluation/criterion',
            '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="program_code" value="' . LayoutView::e($wb['program_code']) . '">'
            . '<input type="hidden" name="section_id" value="' . (int) $crit['section_id'] . '">'
            . '<input type="hidden" name="row_version" value="' . (int) $crit['row_version'] . '">'
            . '<label class="modal-label">Evaluator Observations<textarea name="evidence_notes" rows="4" class="form-control form-control-sm" placeholder="Summarize verified compliance evidence or gaps...">' . LayoutView::e((string) $crit['evidence_notes']) . '</textarea></label>',
            'Save Observations'
        );

        $findingModals = '';
        if ($wb['is_steering']) {
            $findingModals = $this->wrapWizardModal(
                'modal-add-finding',
                'Pin Steering Committee Finding',
                'Official CHED-NCR Compliance Review',
                'Select the specific requirement or task, choose severity (Review Insight or Blocker / Issue), and describe the exact deficiency or action needed by the Lead PIC.',
                '/api/tracker/comment',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<label class="modal-label">Requirement / Task<select name="deliverable_id" class="form-select form-select-sm">' . $taskOptions . '</select></label>'
                . '<label class="modal-label">Finding Severity<select name="tag" class="form-select form-select-sm"><option value="Review Insight">Review Insight (Advisory / Action Needed)</option><option value="Blocker / Issue">Blocker / Issue (Blocks CHED Submission)</option></select></label>'
                . '<label class="modal-label">Finding / Action Needed<textarea name="body" rows="4" class="form-control form-control-sm" placeholder="Describe the CHED compliance gap or required remediation..." required></textarea></label>',
                'Pin Finding'
            ) . $this->wrapWizardModal(
                'modal-resolve-finding',
                'Resolve Steering Committee Finding',
                'Close Open Compliance Finding',
                'Confirm that the deficiency has been verified and addressed. Optionally record a resolution note for the Area audit trail.',
                '/api/tracker/comment/resolve',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="comment_id" id="res-fn-id" value="">'
                . '<input type="hidden" name="action" value="resolve">'
                . '<div id="res-fn-preview" class="wizard-preview-box"></div>'
                . '<label class="modal-label">Resolution Note (optional)<textarea name="resolution_note" id="res-fn-note" rows="3" class="form-control form-control-sm" placeholder="Explain how this finding was verified and resolved..."></textarea></label>',
                'Mark Resolved'
            );
        }

        $modals = $this->renderSharedModals($csrf, $wb['officers'], (bool) $wb['is_steering'], $wb['program_code'], (int) $crit['section_id']) . $obsModal . $findingModals;
        return LayoutView::render('Area Focus Workbench', $breadcrumb . $header . $hero . $leftCol . $obsCard . $modals, $session, $cycleCtx);
    }

    /**
     * Live Print / Preview replica of the Official CHED-NCR Evaluation Instrument Template.
     *
     * @param array<string, mixed> $session
     */
    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function renderPrintInstrument(array $session, string $programCode = 'BSCS', array $query = []): string
    {
        return (new PrintToolkitController($this->pdo))->renderPrintInstrument($session, $programCode, $query);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function renderBinderToolkit(array $session, array $query): string
    {
        return (new PrintToolkitController($this->pdo))->renderBinderToolkit($session, $query);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function renderPrintTracker(array $session, array $query): string
    {
        return (new PrintToolkitController($this->pdo))->renderPrintTracker($session, $query);
    }

    private function handleDriveVerify(int $oid, array $roles, array $input): array
    {
        $deliverableId = (int) ($input['deliverable_id'] ?? 0);
        $url = trim((string) ($input['url'] ?? ''));
        if ($deliverableId <= 0 || $url === '' || strlen($url) > 512) {
            throw new RuntimeException('deliverable_id and a valid Drive URL (max 512 chars) are required.', 422);
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!is_array($parts) || $scheme !== 'https' || !in_array($host, ['drive.google.com', 'docs.google.com'], true) || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('URL must be an https://drive.google.com or https://docs.google.com link without credentials.', 422);
        }

        $tracker = new TrackerService($this->pdo);
        $deliv = $tracker->fetchDeliverable($deliverableId);
        (new CycleService($this->pdo))->requireWritableCycle((int) $deliv['cycle_id']);

        $isOwner = ((int) $deliv['lead_officer_id'] === $oid) || ((int) ($deliv['co_owner_officer_id'] ?? 0) === $oid);
        if (!$isOwner && !Rbac::isSteeringCommittee($roles)) {
            throw new RuntimeException('Only the assigned PIC or Steering Committee can verify Drive links.', 403);
        }

        $reachable = false;
        $httpCode = 0;
        if (function_exists('curl_init') && empty($input['skip_network'])) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_NOBODY => true,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => false,
                    CURLOPT_TIMEOUT => 10,
                    CURLOPT_CONNECTTIMEOUT => 5,
                    CURLOPT_MAXFILESIZE => 10485760,
                    CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                ]);
                curl_exec($ch);
                $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                curl_close($ch);
                $reachable = $httpCode >= 200 && $httpCode < 400;
            }
        }

        $syncStatus = $reachable ? 'SYNCED' : 'LOCAL_ONLY';
        $hygieneStatus = $reachable ? 'CLEAN' : 'PENDING';
        $this->pdo->prepare(
            'UPDATE v3_deliverables SET sync_status = ?, hygiene_gate_status = ?, row_version = row_version + 1 WHERE deliverable_id = ?'
        )->execute([$syncStatus, $hygieneStatus, $deliverableId]);

        return [
            'status' => 200,
            'json' => [
                'ok' => true,
                'deliverable_id' => $deliverableId,
                'reachable' => $reachable,
                'http_status' => $httpCode,
                'sync_status' => $syncStatus,
                'hygiene_gate_status' => $hygieneStatus,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     * @return array{status: int, json: array<string, mixed>}
     */
    public function handleGetApi(string $path, array $session, array $query): array
    {
        try {
            $oid = (int) $session['officer_id'];
            $roles = $session['roles'] ?? [];
            $cycleSvc = new CycleService($this->pdo);
            $qCycleId = isset($query['cycle_id']) && (int) $query['cycle_id'] > 0 ? (int) $query['cycle_id'] : null;
            $activeCycle = $cycleSvc->resolveActiveCycle($session, $qCycleId);

            if ($path === '/api/cycles') {
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'cycles' => $cycleSvc->listCycles($query),
                    'active_cycle_id' => (int) $activeCycle['cycle_id'],
                ]];
            }
            if ($path === '/api/cycles/preview') {
                if (!Rbac::canManageCycles($roles)) {
                    throw new RuntimeException('Only Super Admin, MIS Admin, or Secretariat may preview carry-forward.', 403);
                }
                $srcId = (int) ($query['source_cycle_id'] ?? 0);
                $scopeRaw = strtoupper(trim((string) ($query['program_scope_csv'] ?? 'BSCS')));
                $progs = array_values(array_filter(array_map('trim', explode(',', $scopeRaw)), static fn (string $s): bool => $s !== ''));
                $incPart1 = filter_var($query['inherit_part1'] ?? '1', FILTER_VALIDATE_BOOLEAN);
                return ['status' => 200, 'json' => ['ok' => true, 'preview' => $cycleSvc->previewCarryForward($srcId, $progs, !$incPart1)]];
            }
            if ($path === '/api/dashboard') {
                $dash = (new DashboardService($this->pdo))->getDashboardData($oid, $roles, $activeCycle);
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'cycle' => $activeCycle,
                    'mode' => (string) ($query['mode'] ?? 'execution'),
                    'dashboard' => $dash,
                ]];
            }
            if ($path === '/api/tracker') {
                $data = (new TrackerService($this->pdo))->listForTracker($oid, $roles, $query, $activeCycle);
                $flat = is_array($data['flat'] ?? null) ? array_values($data['flat']) : [];
                $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));
                $offset = max(0, (int) ($query['offset'] ?? 0));
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'items' => array_slice($flat, $offset, $limit),
                    'total' => count($flat),
                    'limit' => $limit,
                    'offset' => $offset,
                    'cycle' => $activeCycle,
                ]];
            }
            if ($path === '/api/evaluation') {
                $eval = new EvaluationService($this->pdo);
                $prog = strtoupper(trim((string) ($query['program_code'] ?? ($activeCycle['program_code'] ?: 'BSCS'))));
                $showArch = !empty($query['show_archived']);
                $tree = $eval->getProgramEvaluationTree($prog, $showArch, $activeCycle);
                if (!empty($query['part_type'])) {
                    $pt = strtoupper(trim((string) $query['part_type']));
                    $tree = array_values(array_filter($tree, static fn(array $s): bool => ($s['part_type'] ?? '') === $pt));
                }
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'cycle' => $activeCycle,
                    'program_code' => $prog,
                    'sections' => $tree,
                    'deliverables_by_section' => $eval->getProgramDeliverablesBySection($prog, $showArch, $activeCycle),
                ]];
            }
            if (preg_match('#^/api/deliverables/(\d+)$#', $path, $m)) {
                $did = (int) $m[1];
                $deliv = (new TrackerService($this->pdo))->fetchDeliverable($did);
                $mStmt = $this->pdo->prepare('SELECT program_code, section_id FROM v4_deliverable_criteria_map WHERE deliverable_id = ? ORDER BY program_code, section_id');
                $mStmt->execute([$did]);
                $cStmt = $this->pdo->prepare(
                    'SELECT c.comment_id, c.deliverable_id, c.officer_id, o.full_name, c.tag, c.body, c.resolved_at, c.resolution_note, c.archived_at, c.created_at
                     FROM v4_deliverable_comments c LEFT JOIN officers o ON o.officer_id = c.officer_id
                     WHERE c.deliverable_id = ? ORDER BY c.created_at DESC, c.comment_id DESC'
                );
                $cStmt->execute([$did]);
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'deliverable' => $deliv,
                    'mappings' => $mStmt->fetchAll(PDO::FETCH_ASSOC),
                    'comments' => $cStmt->fetchAll(PDO::FETCH_ASSOC),
                ]];
            }
            if ($path === '/api/comments') {
                $did = (int) ($query['deliverable_id'] ?? 0);
                if ($did <= 0) {
                    throw new RuntimeException('deliverable_id is required.', 422);
                }
                (new TrackerService($this->pdo))->fetchDeliverable($did);
                $cStmt = $this->pdo->prepare(
                    'SELECT c.comment_id, c.deliverable_id, c.officer_id, o.full_name, c.tag, c.body, c.resolved_at, c.resolution_note, c.archived_at, c.created_at
                     FROM v4_deliverable_comments c LEFT JOIN officers o ON o.officer_id = c.officer_id
                     WHERE c.deliverable_id = ? ORDER BY c.created_at DESC, c.comment_id DESC'
                );
                $cStmt->execute([$did]);
                return ['status' => 200, 'json' => ['ok' => true, 'comments' => $cStmt->fetchAll(PDO::FETCH_ASSOC)]];
            }
            if ($path === '/api/roster') {
                if (!Rbac::isSuperAdmin($roles)) {
                    throw new RuntimeException('Only Super Admin or MIS Admin may view roster API.', 403);
                }
                $officers = (new \App\Domain\RosterRepository($this->pdo))->listOfficersWithRoles();
                $limit = max(1, min(200, (int) ($query['limit'] ?? 50)));
                $offset = max(0, (int) ($query['offset'] ?? 0));
                $modeStmt = $this->pdo->query("SELECT setting_value FROM v4_system_settings WHERE setting_key = 'totp_enforcement_mode' LIMIT 1");
                $totpMode = $modeStmt !== false ? (string) ($modeStmt->fetchColumn() ?: 'super_admin_only') : 'super_admin_only';
                return ['status' => 200, 'json' => [
                    'ok' => true,
                    'officers' => array_slice($officers, $offset, $limit),
                    'total' => count($officers),
                    'totp_enforcement_mode' => $totpMode,
                ]];
            }
            return ['status' => 404, 'json' => ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'API endpoint not found.']]];
        } catch (RuntimeException $e) {
            $code = in_array((int) $e->getCode(), [400, 401, 403, 404, 409, 422, 423], true) ? (int) $e->getCode() : 422;
            return ['status' => $code, 'json' => ['ok' => false, 'error' => ['code' => 'HTTP_' . $code, 'message' => $e->getMessage()]]];
        } catch (\Throwable) {
            return ['status' => 500, 'json' => ['ok' => false, 'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Unexpected server error.']]];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, json: array<string, mixed>}
     */
    public function handleApi(string $path, array $session, array $input): array
    {
        try {
            $oid = (int) $session['officer_id'];
        $this->viewerOfficerId = $oid;
            $roles = $session['roles'] ?? [];
            $tracker = new TrackerService($this->pdo);
            $eval = new EvaluationService($this->pdo);
            $activeCycle = (new CycleService($this->pdo))->resolveActiveCycle($session);

            return match ($path) {
                '/api/cycles/select' => $this->handleCycleSelect($session, $input),
                '/api/cycles/create' => $this->handleCycleCreate($oid, $roles, $input),
                '/api/cycles/update' => $this->handleCycleUpdate($oid, $roles, $input),
                '/api/cycles/status' => $this->handleCycleStatus($oid, $roles, $input),
                '/api/cycles/default' => $this->handleCycleDefault($oid, $roles, $input),
                '/api/cycles/transfer-part1' => $this->handleCycleTransferPart1($oid, $roles, $input),
                '/api/tracker/update' => ['status' => 200, 'json' => ['ok' => true] + $tracker->updateDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)],
                '/api/tracker/transition' => ['status' => 200, 'json' => ['ok' => true] + $tracker->transitionDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)],
                '/api/tracker/create' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->createDeliverable($oid, $roles, $input, $activeCycle)]],
                '/api/tracker/archive' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->archiveDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/restore' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->restoreDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/edit-structure' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->editDeliverableStructure((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/binder-check' => ['status' => 200, 'json' => ['ok' => true] + $tracker->setBinderCheck((int) ($input['deliverable_id'] ?? 0), (string) ($input['program_code'] ?? ''), !empty($input['in_binder']), $oid, (int) $activeCycle['cycle_id'])],
                '/api/tracker/comment' => ['status' => 200, 'json' => ['ok' => true, 'comment' => $tracker->addComment((int) ($input['deliverable_id'] ?? 0), $oid, (string) ($input['tag'] ?? 'Progress Note'), (string) ($input['body'] ?? ''), $roles)]],
                '/api/tracker/comment/resolve' => ['status' => 200, 'json' => ['ok' => true, 'comment' => $tracker->resolveComment((int) ($input['comment_id'] ?? 0), $oid, $roles, (string) ($input['action'] ?? 'resolve'), (string) ($input['resolution_note'] ?? ''))]],
                '/api/tracker/comment/archive' => ['status' => 200, 'json' => ['ok' => true, 'comment' => $tracker->archiveComment((int) ($input['comment_id'] ?? 0), $oid, $roles, (string) ($input['action'] ?? 'archive'))]],
                '/api/tracker/comment/delete' => ['status' => 200, 'json' => ['ok' => true] + $tracker->deleteComment((int) ($input['comment_id'] ?? 0), $oid, $roles)],
                '/api/tracker/request-reassignment' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->requestReassignment(
                    (int) ($input['deliverable_id'] ?? 0),
                    $oid,
                    $roles,
                    (int) ($input['proposed_officer_id'] ?? 0),
                    (string) ($input['reason'] ?? ''),
                    (int) ($input['row_version'] ?? 0),
                    isset($input['proposed_co_owner_officer_id']) && (int) $input['proposed_co_owner_officer_id'] > 0 ? (int) $input['proposed_co_owner_officer_id'] : null
                )]],
                '/api/tracker/resolve-reassignment' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->resolveReassignment((int) ($input['deliverable_id'] ?? 0), $oid, $roles, (string) ($input['decision'] ?? 'decline'))]],
                '/api/evaluation/map' => ['status' => 200, 'json' => ['ok' => true, 'tree' => $eval->linkDeliverable((int) ($input['deliverable_id'] ?? 0), (string) ($input['program_code'] ?? ''), (int) ($input['section_id'] ?? 0), (string) ($input['action'] ?? 'link'), $roles)]],
                '/api/evaluation/criterion' => ['status' => 200, 'json' => ['ok' => true, 'criterion' => $eval->updateStandaloneCriterion((string) ($input['program_code'] ?? ''), (int) ($input['section_id'] ?? 0), $oid, $roles, $input)]],
                '/api/evaluation/section/update' => ['status' => 200, 'json' => ['ok' => true, 'section' => $eval->updateSection((int) ($input['section_id'] ?? 0), $roles, $input, $oid)]],
                '/api/drive/verify' => $this->handleDriveVerify($oid, $roles, $input),
                '/api/presence/ping' => $this->handlePresencePing($session, (string) ($input['current_path'] ?? '/')),
                default => ['status' => 404, 'json' => ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'API endpoint not found.']]],
            };
        } catch (RuntimeException $e) {
            $code = in_array((int) $e->getCode(), [400, 401, 403, 404, 409, 422, 423], true) ? (int) $e->getCode() : 422;
            $errCode = $code === 423 ? 'CYCLE_LOCKED' : ($code === 409 ? 'VERSION_CONFLICT' : 'HTTP_' . $code);
            return ['status' => $code, 'json' => ['ok' => false, 'error' => ['code' => $errCode, 'message' => $e->getMessage()]]];
        } catch (\Throwable $e) {
            return ['status' => 500, 'json' => ['ok' => false, 'error' => ['code' => 'INTERNAL_ERROR', 'message' => 'Unexpected server error.']]];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleSelect(array $session, array $input): array
    {
        $cycleId = (int) ($input['cycle_id'] ?? 0);
        $cycleSvc = new CycleService($this->pdo);
        $cycle = $cycleSvc->getCycle($cycleId);
        if ($cycle === null) {
            return ['status' => 404, 'json' => ['ok' => false, 'error' => ['code' => 'NOT_FOUND', 'message' => 'Compliance cycle not found.']]];
        }
        $sessionId = (int) ($session['session_id'] ?? 0);
        if ($sessionId > 0) {
            (new SessionManager($this->pdo))->setActiveCycle($sessionId, $cycleId);
        }
        return ['status' => 200, 'json' => ['ok' => true, 'cycle' => $cycle]];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleCreate(int $oid, array $roles, array $input): array
    {
        if (!Rbac::canManageCycles($roles)) {
            return ['status' => 403, 'json' => ['ok' => false, 'error' => ['code' => 'HTTP_403', 'message' => 'Only Super Admin or Secretariat can create compliance cycles.']]];
        }
        $res = (new CycleService($this->pdo))->createCycle($input, $oid);
        return ['status' => 201, 'json' => ['ok' => true] + $res];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleUpdate(int $oid, array $roles, array $input): array
    {
        if (!Rbac::canManageCycles($roles)) {
            return ['status' => 403, 'json' => ['ok' => false, 'error' => ['code' => 'HTTP_403', 'message' => 'Only Super Admin or Secretariat can update compliance cycles.']]];
        }
        $updated = (new CycleService($this->pdo))->updateCycleMetadata((int) ($input['cycle_id'] ?? 0), $input, $oid);
        return ['status' => 200, 'json' => ['ok' => true, 'cycle' => $updated]];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleStatus(int $oid, array $roles, array $input): array
    {
        if (!Rbac::canManageCycles($roles)) {
            return ['status' => 403, 'json' => ['ok' => false, 'error' => 'Only Super Admin or Secretariat can change cycle status.']];
        }
        $cycle = (new CycleService($this->pdo))->updateCycleStatus(
            (int) ($input['cycle_id'] ?? 0),
            (string) ($input['cycle_status'] ?? ''),
            $oid
        );
        return ['status' => 200, 'json' => ['ok' => true, 'cycle' => $cycle]];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleDefault(int $oid, array $roles, array $input): array
    {
        if (!Rbac::canManageCycles($roles)) {
            return ['status' => 403, 'json' => ['ok' => false, 'error' => 'Only Super Admin or Secretariat can set default cycle.']];
        }
        $cycle = (new CycleService($this->pdo))->setDefaultCycle((int) ($input['cycle_id'] ?? 0), $oid);
        return ['status' => 200, 'json' => ['ok' => true, 'cycle' => $cycle]];
    }

    /**
     * @param list<string> $roles
     * @param array<string, mixed> $input
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handleCycleTransferPart1(int $oid, array $roles, array $input): array
    {
        if (!Rbac::canManageCycles($roles)) {
            return ['status' => 403, 'json' => ['ok' => false, 'error' => 'Only Super Admin or Secretariat can transfer Part I host ownership.']];
        }
        $res = (new CycleService($this->pdo))->transferPart1Host(
            (int) ($input['from_cycle_id'] ?? 0),
            (int) ($input['to_cycle_id'] ?? 0),
            $oid
        );
        return ['status' => 200, 'json' => ['ok' => true] + $res];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handlePresencePing(array $session, string $currentPath): array
    {
        $pres = new PresenceService($this->pdo);
        $pres->ping((int) $session['session_id'], (int) $session['officer_id'], $currentPath);
        return ['status' => 200, 'json' => ['ok' => true, 'viewers' => $pres->listActiveViewers($currentPath)]];
    }

    /**
     * @param array<string, mixed> $fn
     */
    private function renderFindingCard(array $fn, bool $isSteering, bool $hideAddressed = true): string
    {
        $isArchived = !empty($fn['archived_at']);
        $isResolved = !empty($fn['resolved_at']);
        $state = $isArchived ? 'archived' : ($isResolved ? 'resolved' : 'open');
        $cardCls = ($isArchived || $isResolved) ? 'finding-card is-addressed' : 'finding-card is-open';
        $tagCls = ((string) $fn['tag'] === 'Blocker / Issue') ? 'badge-err' : 'badge-warn';
        $stateBadge = $isArchived
            ? '<span class="badge-acts badge-neutral">Archived</span>'
            : ($isResolved
                ? '<span class="badge-acts badge-ok">Resolved</span>'
                : '<span class="badge-acts badge-err">Open</span>');
        $fnTs = !empty($fn['created_at']) ? date('M j, Y g:i A', strtotime((string) $fn['created_at'])) : '';
        $resMeta = '';
        if ($isResolved) {
            $resTs = date('M j, Y g:i A', strtotime((string) $fn['resolved_at']));
            $resMeta = '<div class="resolution-note"><strong>Resolved by ' . LayoutView::e((string) ($fn['resolved_by_name'] ?: 'Steering Committee')) . '</strong>'
                . ' <span class="note-ts">&bull; ' . LayoutView::e($resTs) . '</span>'
                . (!empty($fn['resolution_note']) ? '<div>' . LayoutView::e((string) $fn['resolution_note']) . '</div>' : '')
                . '</div>';
        }
        $fnAction = '';
        if ($isSteering) {
            $fid = (int) $fn['comment_id'];
            if ($isArchived) {
                $fnAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-archive-finding="' . $fid . ':restore">Restore</button>';
            } elseif ($isResolved) {
                $fnAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-reopen-finding="' . $fid . '">Reopen</button>'
                    . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-archive-finding="' . $fid . ':archive">Archive</button>';
            } else {
                $fnPayload = LayoutView::e(json_encode([
                    'comment_id' => $fid,
                    'code' => (string) ($fn['doc_code'] ?: $fn['item_code']),
                    'tag' => (string) $fn['tag'],
                    'body' => (string) $fn['body'],
                ], JSON_THROW_ON_ERROR));
                $fnAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-resolve-finding="' . $fnPayload . '">Resolve</button>'
                    . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-archive-finding="' . $fid . ':archive">Archive</button>';
            }
            $fnAction .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-delete-finding="' . $fid . '">Delete</button>';
        }
        $hiddenAttr = ($hideAddressed && ($isResolved || $isArchived)) ? ' hidden' : '';
        return '<div class="' . $cardCls . '" data-finding-state="' . $state . '"' . $hiddenAttr . '>'
            . '<div class="note-meta"><strong>' . LayoutView::e((string) ($fn['doc_code'] ?: $fn['item_code'])) . '</strong>'
            . '<div class="finding-badges"><span class="badge-acts ' . $tagCls . '">' . LayoutView::e((string) $fn['tag']) . '</span>' . $stateBadge . '</div></div>'
            . '<div>' . LayoutView::e((string) $fn['body']) . '</div>'
            . $resMeta
            . '<div class="finding-meta-row"><span class="note-ts">' . LayoutView::e((string) ($fn['author_name'] ?: 'Steering Committee')) . ($fnTs !== '' ? ' &bull; ' . LayoutView::e($fnTs) : '') . '</span><div class="row-actions-wrap">' . $fnAction . '</div></div>'
            . '</div>';
    }

    /**
     * @param array<string, mixed> $cm
     */
    private function renderCommentCard(array $cm, bool $hideAuditByDefault = false): string
    {
        $isSys = (string) $cm['tag'] === 'System Audit';
        $kind = $isSys ? 'audit' : 'note';
        $cmTs = !empty($cm['created_at']) ? date('M j, Y g:i A', strtotime((string) $cm['created_at'])) : '';
        $hiddenAttr = ($hideAuditByDefault && $isSys) ? ' hidden' : '';
        return '<div class="note-card' . ($isSys ? ' is-system' : '') . '" data-comment-kind="' . $kind . '"' . $hiddenAttr . '>'
            . '<div class="note-meta"><strong>' . LayoutView::e((string) ($cm['author_name'] ?: 'System')) . '</strong>'
            . '<span class="badge-acts badge-neutral">' . LayoutView::e((string) $cm['tag']) . ' &bull; ' . LayoutView::e((string) ($cm['doc_code'] ?: $cm['item_code'])) . '</span></div>'
            . '<div>' . LayoutView::e((string) $cm['body']) . '</div>'
            . ($cmTs !== '' ? '<div class="note-ts mt-xs">' . LayoutView::e($cmTs) . '</div>' : '')
            . '</div>';
    }

    /**
     * @param array<string, mixed> $r
     */
    private function renderDeliverableRow(array $r, bool $isSteering, bool $showResolve = false, string $partSlug = '', string $areaSlug = '', bool $allowCuration = false, int $contextSectionId = 0, string $extraActionsHtml = '', string $binderProgram = ''): string
    {
        $did = (int) $r['deliverable_id'];
        $isExec = (string) ($r['task_type'] ?? 'DOCUMENT') === 'EXECUTION';
        $codePrefix = $isExec ? 'Task Code' : 'Doc Code';
        $codeVal = LayoutView::e((string) ($r['doc_code'] ?: $r['item_code']));
        $typeBadge = $isExec ? '<span class="badge-acts badge-neutral">Admin Task</span>' : '<span class="badge-acts badge-info">Document</span>';
        $status = (string) $r['v4_status'];
        $statusCls = match ($status) {
            'Finalized' => 'badge-ok',
            'For Review' => 'badge-info',
            'Drafting' => 'badge-warn',
            default => 'badge-neutral',
        };

        $linksHtml = '';
        if ($isExec) {
            $linksHtml = '<span class="badge-acts badge-neutral">Action task &mdash; no PDF</span>'
                . (!empty($r['completion_note']) ? '<div class="muted-sm mt-xs">' . LayoutView::e((string) $r['completion_note']) . '</div>' : '');
        } else {
            $revLink = !empty($r['for_review_url']) ? '<a class="url-chip" href="' . LayoutView::e((string) $r['for_review_url']) . '" target="_blank" rel="noopener">Working Folder</a>' : '<span class="badge-acts badge-neutral">No Working Folder</span>';
            $finLink = !empty($r['finalized_url']) ? '<a class="url-chip is-pdf" href="' . LayoutView::e((string) $r['finalized_url']) . '" target="_blank" rel="noopener">Final PDF</a>' : '<span class="badge-acts badge-neutral">Final PDF pending</span>';
            $priorLink = !empty($r['prior_pdf_url']) ? '<a class="url-chip is-prior-ref" href="' . LayoutView::e((string) $r['prior_pdf_url']) . '" target="_blank" rel="noopener noreferrer">Prior Cycle Ref PDF (Read-Only)</a>' : '';
            $linksHtml = '<div class="col-stack-xs">' . $revLink . $finLink . $priorLink . '</div>';
        }
        if ($binderProgram !== '') {
            $inBinder = !empty($r['in_binder']);
            $bCls = $inBinder ? 'btn-acts btn-acts-success btn-acts-sm binder-toggle-btn is-in-binder' : 'btn-acts btn-acts-outline btn-acts-sm binder-toggle-btn';
            $bLbl = $inBinder ? '&#10003; In ' . LayoutView::e($binderProgram) . ' Binder' : '&#9744; Not in ' . LayoutView::e($binderProgram) . ' Binder';
            $linksHtml .= '<div class="mt-xs"><button type="button" class="' . $bCls . '" data-binder-check="1" data-deliverable-id="' . $did . '" data-program="' . LayoutView::e($binderProgram) . '" data-in-binder="' . ($inBinder ? '1' : '0') . '" aria-pressed="' . ($inBinder ? 'true' : 'false') . '">' . $bLbl . '</button></div>';
        }

        $reqBadge = '';
        if (!empty($r['requested_to_name'])) {
            $coReqLbl = !empty($r['requested_co_owner_name']) ? ' &bull; Co: ' . LayoutView::e((string) $r['requested_co_owner_name']) : '';
            $reqBadge = '<div class="reassign-box"><span class="badge-acts badge-warn">Reassign &rarr; Lead: ' . LayoutView::e((string) $r['requested_to_name']) . $coReqLbl . '</span>';
            if ($showResolve && $isSteering) {
                $reqBadge .= '<div class="row-actions-wrap mt-xs">'
                    . '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-resolve-reassign="' . $did . '" data-decision="approve">Approve</button>'
                    . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-resolve-reassign="' . $did . '" data-decision="decline">Decline</button></div>';
            }
            $reqBadge .= '</div>';
        }

        $payloadAttr = LayoutView::e(json_encode([
            'deliverable_id' => $did,
            'row_version' => (int) $r['row_version'],
            'task_type' => (string) ($r['task_type'] ?? 'DOCUMENT'),
            'v4_status' => $status,
            'lead_officer_id' => (int) $r['lead_officer_id'],
            'co_owner_officer_id' => (int) ($r['co_owner_officer_id'] ?? 0),
            'for_review_url' => (string) ($r['for_review_url'] ?? ''),
            'finalized_url' => (string) ($r['finalized_url'] ?? ''),
            'completion_note' => (string) ($r['completion_note'] ?? ''),
            'title' => (string) $r['required_artifact'],
            'requirement_description' => (string) ($r['requirement_description'] ?? ''),
            'eval_area' => (string) ($r['eval_area'] ?? ''),
            'program_scope' => (string) ($r['program_scope'] ?? 'BSCS'),
            'doc_code' => (string) ($r['doc_code'] ?? ''),
            'finding_summary' => (string) ($r['finding_summary'] ?? ''),
            'target_gate_date' => (string) ($r['target_gate_date'] ?? '2027-01-09'),
            'section_id' => $contextSectionId,
            'mapped_section_ids' => array_values(array_map('intval', $r['mapped_section_ids'] ?? ($contextSectionId > 0 ? [$contextSectionId] : []))),
        ], JSON_THROW_ON_ERROR));

        $isArchived = !empty($r['archived_at']);
        $archBadge = $isArchived ? ' <span class="badge-acts badge-err">Archived</span>' : '';
        $curationBtns = '';
        if ($allowCuration && $isSteering) {
            if ($isArchived) {
                $curationBtns = '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-restore-row="' . $payloadAttr . '">Restore</button>';
            } else {
                $curationBtns = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-edit-structure="' . $payloadAttr . '">Edit / Remap</button>'
                    . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-archive-row="' . $payloadAttr . '">Archive</button>';
            }
        }

        $grpAttrs = ($partSlug !== '' ? ' data-part-grp="' . LayoutView::e($partSlug) . '"' : '')
            . ($areaSlug !== '' ? ' data-area-grp="' . LayoutView::e($areaSlug) . '"' : '');

        $leadId = (int) ($r['lead_officer_id'] ?? 0);
        $canFinalize = $isSteering && $this->viewerOfficerId > 0 && $this->viewerOfficerId !== $leadId;
        $primaryAction = '';
        $overflowItems = '';
        if ($status === 'Not Started') {
            $primaryAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Drafting" data-mode="transition">Start Drafting &rarr;</button>';
        } elseif ($status === 'Drafting') {
            $primaryAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="transition">Submit for Review &rarr;</button>';
            $overflowItems .= '<button type="button" class="popover-item-btn" data-transition-row="' . $payloadAttr . '" data-target-status="Not Started" data-mode="transition">&larr; Reset to Not Started</button>';
        } elseif ($status === 'For Review') {
            if ($canFinalize) {
                $primaryAction = '<button type="button" class="btn-acts btn-acts-success btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Finalized" data-mode="transition">Approve &amp; Finalize &#10003;</button>';
            }
            $backLabel = $isSteering && $this->viewerOfficerId !== $leadId ? '&larr; Return to Drafting' : '&larr; Withdraw to Drafting';
            $returnBtn = '<button type="button" class="' . ($primaryAction === '' ? 'btn-acts btn-acts-outline btn-acts-sm' : 'popover-item-btn') . '" data-transition-row="' . $payloadAttr . '" data-target-status="Drafting" data-mode="transition">' . $backLabel . '</button>';
            if ($primaryAction === '') {
                $primaryAction = $returnBtn;
            } else {
                $overflowItems .= $returnBtn;
            }
            if (!$canFinalize) {
                $overflowItems .= '<button type="button" class="popover-item-btn" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="links">Edit Links</button>';
            }
        } elseif ($status === 'Finalized' && $isSteering) {
            $primaryAction = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="transition">&larr; Reopen</button>';
        }

        $overflowItems .= '<button type="button" class="popover-item-btn" data-reassign-row="' . $payloadAttr . '">Request Reassign</button>';
        if ($allowCuration && $isSteering) {
            if ($isArchived) {
                $overflowItems .= '<button type="button" class="popover-item-btn" data-restore-row="' . $payloadAttr . '">Restore Requirement</button>';
            } else {
                $overflowItems .= '<button type="button" class="popover-item-btn" data-edit-structure="' . $payloadAttr . '">Edit / Remap</button>'
                    . '<button type="button" class="popover-item-btn is-danger" data-archive-row="' . $payloadAttr . '">Archive Requirement</button>';
            }
        }
        $popId = 'deliv-more-' . $did . '-' . ($contextSectionId > 0 ? $contextSectionId : 't');
        $overflowMenu = '<div class="popover-anchor">'
            . '<button type="button" class="row-more-btn" data-popover-btn="' . $popId . '" aria-expanded="false" aria-haspopup="true" aria-label="More actions for ' . $codeVal . '">&hellip;</button>'
            . '<div id="' . $popId . '" class="popover-menu is-narrow" hidden>' . $overflowItems . '</div>'
            . '</div>';

        $pts = number_format(TrackerService::statusPoints($status), 2);
        $stageOrder = ['Not Started' => 0, 'Drafting' => 1, 'For Review' => 2, 'Finalized' => 3];
        $curStageIdx = $stageOrder[$status] ?? 0;
        $stageLabels = ['NS' => 'Not Started (0.00)', 'D' => 'Drafting (0.25)', 'R' => 'For Review (0.50)', 'F' => 'Finalized (1.00)'];
        $trailHtml = '<div class="trk-stage-trail" aria-label="Progress Stage">';
        $idx = 0;
        foreach ($stageLabels as $short => $fullLbl) {
            $stepCls = $idx < $curStageIdx ? 'is-done' : ($idx === $curStageIdx ? 'is-current' : 'is-todo');
            $trailHtml .= '<span class="trk-stage-dot ' . $stepCls . '" title="' . LayoutView::e($fullLbl) . '">' . $short . '</span>';
            $idx++;
        }
        $trailHtml .= '</div>';

        $scopeBadge = !empty($r['program_scope'])
            ? ' <span class="badge-acts badge-neutral">' . LayoutView::e((string) $r['program_scope']) . '</span>'
            : '';
        $coOwnerHtml = !empty($r['co_owner_name'])
            ? '<div class="muted-sm mt-xs">Co: ' . LayoutView::e((string) $r['co_owner_name']) . '</div>'
            : '';
        $findingHtml = '';
        if (!empty($r['latest_finding']) && is_array($r['latest_finding'])) {
            $lf = $r['latest_finding'];
            $lfOpen = empty($lf['resolved_at']);
            $lfCls = $lfOpen ? 'badge-warn' : 'badge-ok';
            $lfLbl = $lfOpen ? 'Open QA Note' : 'Resolved QA';
            $lfText = mb_strimwidth((string) ($lf['body'] ?? ''), 0, 95, '...');
            $findingHtml = '<div class="mt-xs"><span class="badge-acts ' . $lfCls . '">' . $lfLbl . '</span> <span class="muted-sm">' . LayoutView::e($lfText) . '</span></div>';
        }

        return '<tr id="d-' . $did . '" data-cw-type="' . LayoutView::e((string) ($r['task_type'] ?? 'DOCUMENT')) . '"' . $grpAttrs . '>'
            . '<td><div class="code-prefix-lbl">' . $codePrefix . '</div>'
            . '<span class="mono-code">' . $codeVal . '</span><div class="mt-xs">' . $typeBadge . $scopeBadge . $archBadge . '</div></td>'
            . '<td><strong>' . LayoutView::e((string) $r['required_artifact']) . '</strong>'
            . (!empty($r['requirement_description']) ? '<div class="muted-sm mt-xs">' . LayoutView::e((string) $r['requirement_description']) . '</div>' : '')
            . '<div class="muted-sm">Due: ' . LayoutView::e((string) $r['target_gate_date']) . '</div>'
            . $findingHtml . '</td>'
            . '<td><span class="badge-acts ' . $statusCls . '">' . LayoutView::e($status) . '</span>'
            . '<div class="muted-sm mt-xs">' . $pts . ' / 1.00 pt</div>' . $trailHtml . '</td>'
            . '<td>' . LayoutView::personChip((string) $r['lead_name']) . $coOwnerHtml . $reqBadge . '</td>'
            . '<td>' . $linksHtml . '</td>'
            . '<td><div class="row-actions-wrap">'
            . $primaryAction
            . $overflowMenu
            . $extraActionsHtml
            . '</div></td></tr>';
    }

    /**
     * @param list<array<string, mixed>> $officers
     */
    private function renderSharedModals(string $csrf, array $officers, bool $isSteering, string $defaultProg = 'BSCS', int $defaultSecId = 0): string
    {
        $picOpts = '';
        foreach ($officers as $o) {
            $picOpts .= '<option value="' . (int) $o['officer_id'] . '">' . LayoutView::e((string) $o['full_name']) . '</option>';
        }

        $updateModal = '<div id="modal-update-task" class="wizard-modal-backdrop" hidden><div class="wizard-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="upd-modal-title">'
            . '<div class="wizard-modal-header"><div><h3 class="wizard-modal-title" id="upd-modal-title">Transition Requirement</h3><div class="wizard-modal-subtitle">Guided CHED-RQAT Status Progression</div></div><button type="button" class="wizard-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
            . '<div id="upd-step-1"><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-active">1. Prepare Transition</span><span class="step-pill">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box" id="upd-guide-text"><strong>What you need to do:</strong> Confirm the details below to advance this requirement.</div>'
            . '<input type="hidden" id="upd-csrf" value="' . $csrf . '">'
            . '<input type="hidden" id="upd-id"><input type="hidden" id="upd-ver"><input type="hidden" id="upd-type">'
            . '<input type="hidden" id="upd-target-status"><input type="hidden" id="upd-mode">'
            . '<div id="upd-title" class="wizard-preview-box"></div>'
            . '<div class="transition-banner"><span class="badge-acts badge-neutral" id="upd-from-badge">Not Started</span> <span aria-hidden="true">&rarr;</span> <span class="badge-acts badge-info" id="upd-to-badge">Drafting</span></div>'
            . '<div id="upd-doc-fields" class="wizard-modal-grid">'
            . '<label class="modal-label" id="upd-rev-wrap">Working Folder (For Review) URL<input type="url" id="upd-rev-url" class="form-control form-control-sm" placeholder="https://drive.google.com/..."></label>'
            . '<label class="modal-label" id="upd-fin-wrap">Final PDF (Submission Ready) URL<input type="url" id="upd-fin-url" class="form-control form-control-sm" placeholder="https://drive.google.com/..."></label>'
            . '</div>'
            . '<div id="upd-exec-fields" hidden>'
            . '<label class="modal-label">Completion Note / Optional Proof Link<input type="text" id="upd-note" class="form-control form-control-sm" placeholder="e.g., Posted Fire Exit signage in Annex rooms"></label>'
            . '</div>'
            . '<div id="upd-reason-wrap" hidden>'
            . '<label class="modal-label">Return / Reopen Reason (logged to Area stream)<textarea id="upd-reason" rows="2" class="form-control form-control-sm" placeholder="Explain what needs revision or why this is being reopened..."></textarea></label>'
            . '</div></div>'
            . '<div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button><button type="button" class="btn-acts btn-acts-primary" id="upd-review-btn">Review Transition &rarr;</button></div>'
            . '</div>'
            . '<div id="upd-step-2" hidden><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-done">&#10003; 1. Prepare Transition</span><span class="step-pill is-active">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box"><strong>Confirm transition:</strong> Review the status change and evidence below. Saving updates your Per-Person Tracker, Area rollup, and Dashboard immediately.</div>'
            . '<div id="upd-diff" class="wizard-diff-list"></div>'
            . '<div id="upd-err" class="alert alert-err" hidden></div>'
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" id="upd-back-btn">&larr; Back</button><button type="button" class="btn-acts btn-acts-primary" id="upd-commit-btn">Proceed &amp; Commit</button></div>'
            . '</div></div></div>';

        $reassignModal = $this->wrapWizardModal(
            'modal-reassign-task',
            'Request Reassignment',
            'Transfer Lead PIC & Co-PIC Ownership',
            'Propose a new Lead PIC and optional Co-PIC, then state why reassignment is needed. Your request is routed to the Steering Committee for approval.',
            '/api/tracker/request-reassignment',
            '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="deliverable_id" id="rea-id"><input type="hidden" name="row_version" id="rea-ver">'
            . '<div id="rea-item-banner" class="transition-banner"></div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Proposed Lead PIC<select name="proposed_officer_id" id="rea-lead" class="form-select form-select-sm">' . $picOpts . '</select></label>'
            . '<label class="modal-label">Proposed Co-PIC (Optional)<select name="proposed_co_owner_officer_id" id="rea-co" class="form-select form-select-sm"><option value="">&mdash; None &mdash;</option>' . $picOpts . '</select></label>'
            . '</div>'
            . '<label class="modal-label">Reason for Reassignment<textarea name="reason" id="rea-reason" rows="3" class="form-control form-control-sm" required placeholder="Explain why this item should be reassigned..."></textarea></label>',
            'Submit Request'
        );

        $addModal = '';
        $curationModals = '';
        if ($isSteering) {
            $secGroups = ['PART_I' => '', 'PART_II' => ''];
            $secGroupsPlain = ['PART_I' => '', 'PART_II' => ''];
            $secRows = $this->pdo->query("SELECT section_id, part_type, section_code, title FROM instrument_sections WHERE section_code NOT LIKE 'SB-%' ORDER BY part_type ASC, section_order ASC")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($secRows as $sr) {
                $sId = (int) $sr['section_id'];
                $sCode = (string) $sr['section_code'];
                $pType = (string) $sr['part_type'];
                $areaLbl = EvaluationService::officialAreaLabel($sCode);
                $optText = LayoutView::e($areaLbl . ' (' . $sCode . ') — ' . (string) $sr['title']);
                $selAttr = ($defaultSecId > 0 && $defaultSecId === $sId) ? ' selected' : '';
                $secGroups[$pType] = ($secGroups[$pType] ?? '') . '<option value="' . $sId . '"' . $selAttr . '>' . $optText . '</option>';
                $secGroupsPlain[$pType] = ($secGroupsPlain[$pType] ?? '') . '<option value="' . $sId . '">' . $optText . '</option>';
            }
            $groupedSecOpts = '<option value="">— Select Part &rarr; Area &rarr; Criterion —</option>'
                . ($secGroups['PART_I'] !== '' ? '<optgroup label="Part I: General Requirements">' . $secGroups['PART_I'] . '</optgroup>' : '')
                . ($secGroups['PART_II'] !== '' ? '<optgroup label="Part II: Program Requirements">' . $secGroups['PART_II'] . '</optgroup>' : '');
            $groupedSecOptsMulti = ($secGroupsPlain['PART_I'] !== '' ? '<optgroup label="Part I: General Requirements">' . $secGroupsPlain['PART_I'] . '</optgroup>' : '')
                . ($secGroupsPlain['PART_II'] !== '' ? '<optgroup label="Part II: Program Requirements">' . $secGroupsPlain['PART_II'] . '</optgroup>' : '');
            $groupedSecOptsPlain = '<option value="">— Select Part &rarr; Area &rarr; Criterion —</option>' . $groupedSecOptsMulti;

            $addModal = $this->wrapWizardModal(
                'modal-add-task',
                '+ Add Requirement / Execution Task',
                'Create New CHED Deliverable or Admin Task',
                'Select the target CHED Part, Area, and Criterion, choose Documentary (DOC) or Administrative Execution (TSK), and assign a Lead PIC.',
                '/api/tracker/create',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<label class="modal-label">Part &rarr; Area &rarr; Criterion<select name="section_id" id="add-section-id" class="form-select form-select-sm" required>' . $groupedSecOpts . '</select></label>'
                . '<div class="wizard-modal-grid">'
                . '<label class="modal-label">Task Type<select name="task_type" id="add-task-type" class="form-select form-select-sm"><option value="DOCUMENT">Documentary Requirement (DOC-...)</option><option value="EXECUTION">Administrative Execution (TSK-...)</option></select></label>'
                . '<label id="add-code-label" class="modal-label">Doc Code (DOC-...)<input type="text" name="code" class="form-control form-control-sm" placeholder="Auto-generated if blank"></label>'
                . '</div>'
                . '<label class="modal-label">Title<input type="text" name="title" class="form-control form-control-sm" placeholder="Clear, specific requirement or action title" required></label>'
                . '<label class="modal-label">Description (Optional)<textarea name="requirement_description" id="add-desc" rows="2" class="form-control form-control-sm" placeholder="Exact exhibit, policy, or evidence criteria..."></textarea></label>'
                . '<div class="wizard-modal-grid">'
                . '<label class="modal-label">Program<select name="program_code" class="form-select form-select-sm">' . $this->optList(['BSCS' => 'BSCS', 'BSEMC' => 'BSEMC', 'BSIS' => 'BSIS', 'INSTITUTIONAL' => 'All Programs'], $defaultProg) . '</select></label>'
                . '<label class="modal-label">Assigned PIC<select name="lead_officer_id" class="form-select form-select-sm">' . $picOpts . '</select></label>'
                . '</div>'
                . '<label class="modal-label">Target Due Date<input type="date" name="target_gate_date" class="form-control form-control-sm" value="2027-01-09"></label>',
                'Create Item'
            );

            $curationModals = $this->wrapWizardModal(
                'modal-edit-structure',
                'Edit & Remap Requirement',
                'CHED Instrument Structure Curation',
                'Select the primary CHED Part, Area, and Criterion, update title, description, PIC, or due date, and optionally expand multi-criteria mapping below.',
                '/api/tracker/edit-structure',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="deliverable_id" id="str-id"><input type="hidden" name="row_version" id="str-ver">'
                . '<label class="modal-label">Part &rarr; Area &rarr; Criterion<select name="section_id" id="str-primary-sec" class="form-select form-select-sm">' . $groupedSecOptsPlain . '</select></label>'
                . '<div class="wizard-modal-grid">'
                . '<label class="modal-label">Program<select name="program_scope" id="str-prog" class="form-select form-select-sm"><option value="BSCS">BSCS</option><option value="BSEMC">BSEMC</option><option value="BSIS">BSIS</option><option value="ALL">All Programs</option></select></label>'
                . '<label class="modal-label">Task Type<select name="task_type" id="str-type" class="form-select form-select-sm"><option value="DOCUMENT">Document (DOC)</option><option value="EXECUTION">Admin Task (TSK)</option></select></label>'
                . '</div>'
                . '<div class="wizard-modal-grid">'
                . '<label class="modal-label">Doc / Task Code<input type="text" name="doc_code" id="str-code" class="form-control form-control-sm"></label>'
                . '<label class="modal-label">Target Due Date<input type="date" name="target_gate_date" id="str-date" class="form-control form-control-sm"></label>'
                . '</div>'
                . '<div class="wizard-modal-grid">'
                . '<label class="modal-label">Lead PIC<select name="lead_officer_id" id="str-pic" class="form-select form-select-sm">' . $picOpts . '</select></label>'
                . '<label class="modal-label">Co-PIC (Optional)<select name="co_owner_officer_id" id="str-co" class="form-select form-select-sm"><option value="">&mdash; None &mdash;</option>' . $picOpts . '</select></label>'
                . '</div>'
                . '<label class="modal-label">Part / Area Label<input type="text" name="eval_area" id="str-area" class="form-control form-control-sm"></label>'
                . '<label class="modal-label">Required Artifact / Title<textarea name="required_artifact" id="str-art" rows="2" class="form-control form-control-sm" required></textarea></label>'
                . '<label class="modal-label">Description<textarea name="requirement_description" id="str-desc" rows="3" class="form-control form-control-sm" placeholder="Exact exhibit, policy, or evidence criteria..."></textarea></label>'
                . '<label class="modal-label">Finding / Observation Summary<textarea name="finding_summary" id="str-find" rows="2" class="form-control form-control-sm"></textarea></label>'
                . '<details class="mt-xs"><summary class="muted-sm">Additional Mapped Criteria (optional multi-mapping)</summary>'
                . '<label class="modal-label mt-xs">Mapped Part &rarr; Area &rarr; Criteria (Ctrl/Cmd+Click to select)<select name="section_ids[]" id="str-secs" multiple size="5" class="form-select form-select-sm">' . $groupedSecOptsMulti . '</select></label>'
                . '</details>',
                'Save Structure Changes'
            ) . $this->wrapWizardModal(
                'modal-archive-deliverable',
                'Archive Requirement',
                'Reversible Soft-Archive',
                'Archiving removes this item from active compliance denominators and exports. You can restore it anytime using the Show Archived toggle.',
                '/api/tracker/archive',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="deliverable_id" id="arc-id"><input type="hidden" name="row_version" id="arc-ver">'
                . '<div id="arc-title" class="wizard-preview-box"></div>'
                . '<label class="modal-label">Reason for Archiving<input type="text" name="archive_reason" class="form-control form-control-sm" placeholder="e.g., Duplicate or consolidated into 201 packet" required></label>',
                'Confirm Archive'
            ) . $this->wrapWizardModal(
                'modal-edit-section',
                'Edit Criterion Section',
                'CHED Evaluation Instrument Section',
                'Assign the CHED Part (Part I General or Part II Program) and refine the official criterion title shown in rollups and exports.',
                '/api/evaluation/section/update',
                '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="section_id" id="sec-id">'
                . '<div id="sec-code-lbl" class="mono-code"></div>'
                . '<label class="modal-label">Part<select name="part_type" id="sec-part" class="form-select form-select-sm"><option value="PART_I">Part I: General Requirements</option><option value="PART_II">Part II: Program Requirements</option></select></label>'
                . '<label class="modal-label">Criterion Title<input type="text" name="title" id="sec-title" class="form-control form-control-sm" required></label>',
                'Save Criterion'
            );
        }

        return $updateModal . $reassignModal . $addModal . $curationModals;
    }

    private function wrapWizardModal(
        string $id,
        string $title,
        string $subtitle,
        string $guideText,
        string $apiAction,
        string $fieldsHtml,
        string $commitLabel = 'Proceed &amp; Commit'
    ): string {
        $safeId = LayoutView::e($id);
        return '<div id="' . $safeId . '" class="wizard-modal-backdrop" hidden><div class="wizard-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="' . $safeId . '-title">'
            . '<div class="wizard-modal-header"><div><h3 id="' . $safeId . '-title" class="wizard-modal-title">' . LayoutView::e($title) . '</h3>'
            . ($subtitle !== '' ? '<div class="wizard-modal-subtitle">' . LayoutView::e($subtitle) . '</div>' : '')
            . '</div><button type="button" class="wizard-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
            . '<form data-api-form="' . LayoutView::e($apiAction) . '" data-wizard="1">'
            . '<div data-wiz-step="1"><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-active">1. Prepare Details</span><span class="step-pill">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box"><strong>What you need to do:</strong> ' . LayoutView::e($guideText) . '</div>'
            . $fieldsHtml
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button><button type="button" class="btn-acts btn-acts-primary" data-wiz-next>Review Changes &rarr;</button></div></div>'
            . '<div data-wiz-step="2" hidden><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-done">&#10003; 1. Prepare Details</span><span class="step-pill is-active">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box"><strong>Confirm action:</strong> Verify the summary below before committing. This update is recorded in the audit stream.</div>'
            . '<div class="wizard-diff-list" data-wiz-summary></div>'
            . '<div class="alert alert-err" data-wiz-err hidden></div>'
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-wiz-back>&larr; Back</button><button type="submit" class="btn-acts btn-acts-primary">' . $commitLabel . '</button></div></div>'
            . '</form></div></div>';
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
}
