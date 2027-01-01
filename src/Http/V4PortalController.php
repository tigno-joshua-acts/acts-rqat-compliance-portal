<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\V4DashboardService;
use App\Domain\V4EvaluationService;
use App\Domain\V4PresenceService;
use App\Domain\V4TrackerService;
use App\Security\QrSvgRenderer;
use App\Security\V4Rbac;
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
final class V4PortalController
{
    private int $viewerOfficerId = 0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showDashboard(array $session): string
    {
        $data = (new V4DashboardService($this->pdo))->getDashboardData((int) $session['officer_id'], $session['roles'] ?? []);
        $isSteer = (bool) $data['is_steering'];
        $firstName = LayoutView::e(explode(',', (string) $session['full_name'])[0]);

        $guide = LayoutView::v4GuideBanner(
            'See overall readiness for the Jan 9 internal gate and Jan 27 CHED deadline in one glance.',
            'Spot which program, CHED area, or officer needs help today and jump straight to urgent tasks.',
            '1. Check your Top 3 tasks • 2. Click Update Now • 3. Watch readiness % update live.'
        );

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Unified Compliance Dashboard</h1>'
            . '<p class="page-subtitle">Real-time CHED-NCR GP readiness across BSCS, BSEMC, and BSIS (Per-Person deliverables &amp; Finalized PDFs).</p></div>'
            . '<div class="header-actions">'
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
                . '<a class="btn-acts btn-acts-primary btn-acts-sm" href="/tracker#d-' . $did . '">Update Now</a></div>'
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
        $binderCard = '<div class="panel-card mt-md"><div class="panel-header"><h2>Physical Binder Readiness (In Binder Tracking)</h2><a class="btn-acts btn-acts-outline btn-acts-sm" href="/binder-kit/print?program=BSCS">Open Binder Kit &rarr;</a></div>'
            . '<div class="panel-body"><div class="bar-list">' . $binderRows . '</div></div></div>';

        $progPanel = '<div id="panel-dash-programs" class="dash-mode-panel" role="tabpanel" aria-labelledby="tab-dash-programs" data-dash-mode-panel="programs" hidden>'
            . '<section class="charts-grid" aria-label="Program and Attention Charts">' . $programChartCard . $overseerOrBars . '</section>'
            . $binderCard
            . '</div>';

        $steerPanel = '';
        if ($isSteer) {
            $sk = $data['steering_kpis'];
            $gs = $data['gate_sla'];
            $steerKpiStrip = '<section class="kpi-grid" aria-label="Steering Committee Review KPIs">'
                . '<div class="kpi-tile"><span class="kpi-label">Awaiting Review</span>'
                . '<span class="kpi-value">' . (int) ($sk['awaiting_review'] ?? 0) . '</span>'
                . '<span class="kpi-note">For Review queue across 3 programs</span></div>'
                . '<div class="kpi-tile kpi-warn"><span class="kpi-label">Gate SLA (&gt; 48h Waiting)</span>'
                . '<span class="kpi-value">' . (int) ($gs['stale_review_48h'] ?? 0) . '</span>'
                . '<span class="kpi-note">For Review items waiting &ge; 48 hours</span></div>'
                . '<div class="kpi-tile kpi-err"><span class="kpi-label">Open Insights / Blockers</span>'
                . '<span class="kpi-value">' . (int) ($sk['open_insights'] ?? 0) . '</span>'
                . '<span class="kpi-note">Unresolved Steering findings</span></div>'
                . '<div class="kpi-tile kpi-ok"><span class="kpi-label">Resolved Insights</span>'
                . '<span class="kpi-value">' . (int) ($sk['resolved_insights'] ?? 0) . '</span>'
                . '<span class="kpi-note">Closed Steering review items</span></div>'
                . '</section>';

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
                . '<section class="bottom-grid" aria-label="Gate SLA and Steering Leaderboard">' . $slaCard . $steerCard . '</section>'
                . '</div>';
        }

        $body = $pageHeader
            . $guide
            . $deadlines
            . $modeTabs
            . $execPanel
            . $progPanel
            . $steerPanel;

        return LayoutView::render('Unified Compliance Dashboard', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showTracker(array $session, array $query): string
    {
        $this->viewerOfficerId = (int) $session['officer_id'];
        $svc = new V4TrackerService($this->pdo);
        $data = $svc->listForTracker((int) $session['officer_id'], $session['roles'] ?? [], $query);
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $guide = LayoutView::v4GuideBanner(
            'Track every document you need to upload and every action task you need to finish.',
            'Follow the 4-stage progress trail (Not Started → Drafting → For Review → Finalized), attach Drive links, or print your personal checklist.',
            '1. Filter by your name • 2. Advance each item with workflow buttons • 3. Use Print / Preview Personal Checklist for offline monitoring.'
        );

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

        $filterBar = $trkSyncBar . '<form method="get" action="/tracker" class="filter-card" data-auto-submit="1">'
            . $officerOpts
            . '<div class="filter-field"><label for="trk-prog">Program</label><select id="trk-prog" name="program"><option value="">All</option>'
            . $this->optList(['BSCS' => 'BSCS', 'BSEMC' => 'BSEMC', 'BSIS' => 'BSIS'], $curProg)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-type">Task Type</label><select id="trk-type" name="task_type"><option value="">All</option>'
            . $this->optList(['DOCUMENT' => 'Documentary (DOC)', 'EXECUTION' => 'Admin Execution (TSK)'], $curType)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-stat">Status</label><select id="trk-stat" name="status"><option value="">All</option>'
            . $this->optList(['Not Started' => 'Not Started', 'Drafting' => 'Drafting', 'For Review' => 'For Review', 'Finalized' => 'Finalized'], $curStat)
            . '</select></div>'
            . '<div class="filter-field"><label for="trk-q">Search</label><input id="trk-q" type="search" name="q" value="' . LayoutView::e($curQ) . '" placeholder="Doc/Task code or keyword"></div>'
            . '<div class="filter-actions row-actions-wrap">'
            . '<button type="submit" class="btn-acts btn-acts-primary">Apply Filter</button>'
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
                    $ptsA += V4TrackerService::statusPoints((string) ($ai['v4_status'] ?? 'Not Started'));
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
            . $guide
            . $prioCard
            . $filterBar
            . $treeHtml
            . $modals;

        return LayoutView::render('Per-Person Tracker', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showEvaluationTool(array $session, array $query): string
    {
        $prog = strtoupper((string) ($query['program'] ?? 'BSCS'));
        $isSteering = \App\Security\V4Rbac::isSteeringCommittee($session['roles'] ?? []);
        $this->viewerOfficerId = (int) $session['officer_id'];
        $showArchived = $isSteering && (($query['show_archived'] ?? '') === '1');
        $svc = new V4EvaluationService($this->pdo);
        $tree = $svc->getProgramEvaluationTree($prog, $showArchived);

        $guide = LayoutView::v4GuideBanner(
            'See how each program (BSCS, BSEMC, BSIS) scores against the official CHED Evaluation Tool.',
            'Expand any CHED area, open its Focus Workbench to update deliverables, or open Print / Preview.',
            '1. Pick a program tab • 2. Click Open Workbench on an area • 3. Use Print / Preview anytime.'
        );

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Per-Program Evaluation Tool Tracker</h1>'
            . '<p class="page-subtitle">Weighted point-system % rollups (Not Started 0 &bull; Drafting 0.25 &bull; For Review 0.5 &bull; Finalized 1.0) with workbench sync.</p></div>'
            . '<div class="header-actions">'
            . '<a class="btn-acts btn-acts-outline" href="/binder-kit/print?program=' . LayoutView::e((string) $tree['program_code']) . '">Physical Binder Kit</a>'
            . '<a class="btn-acts btn-acts-primary" href="/instrument/print?program=' . LayoutView::e((string) $tree['program_code']) . '">Print / Preview</a>'
            . '</div></div>';

        // Program tabs matching Stitch V4 .prog-tabs / .prog-btn-group / .prog-tab-btn
        $progPcts = [];
        foreach (V4EvaluationService::PROGRAMS as $p) {
            $pTree = $p === $tree['program_code'] ? $tree : $svc->getProgramEvaluationTree($p);
            $progPcts[$p] = (float) $pTree['program_pct'];
        }
        $tabs = '<div class="prog-tabs" role="region" aria-label="Program Selector"><div class="prog-btn-group" role="tablist" aria-label="Select Degree Program">';
        foreach (V4EvaluationService::PROGRAMS as $p) {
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
        $trackerSvc = new V4TrackerService($this->pdo);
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
                    . '<div class="row-actions-wrap mt-xs">' . $expandBtn . $editCritBtn
                    . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="' . LayoutView::e($wbUrl) . '">Open Workbench</a></div></td>'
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
        return LayoutView::render('Per-Program Evaluation Tool', $pageHeader . $guide . $syncStrip . $tabs . $unifiedCard . $modals, $session);
    }

    /**
     * Unified Area Focus Workbench (/criterion).
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showCriterionWorkbench(array $session, array $query): string
    {
        $prog = strtoupper((string) ($query['program'] ?? 'BSCS'));
        $secId = (int) ($query['section_id'] ?? 1);
        $source = (string) ($query['source'] ?? 'evaluation');
        $showArchived = \App\Security\V4Rbac::isSteeringCommittee($session['roles'] ?? []) && (($query['show_archived'] ?? '') === '1');
        $wb = (new V4EvaluationService($this->pdo))->getCriterionWorkbench($prog, $secId, (int) $session['officer_id'], $session['roles'] ?? [], $source, $showArchived);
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
            . '<div class="panel-header"><h2>Focused Area Tracker</h2><div class="row-actions-wrap">' . $addFindingBtn . $addTaskBtn . '</div></div>'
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
        return LayoutView::render('Area Focus Workbench', $breadcrumb . $header . $hero . $leftCol . $obsCard . $modals, $session);
    }

    /**
     * Live Print / Preview replica of the Official CHED-NCR Evaluation Instrument Template.
     *
     * @param array<string, mixed> $session
     */
    public function renderPrintInstrument(array $session, string $programCode = 'BSCS'): string
    {
        $prog = in_array(strtoupper(trim($programCode)), V4EvaluationService::PROGRAMS, true)
            ? strtoupper(trim($programCode))
            : 'BSCS';
        $progTitles = [
            'BSCS' => 'Bachelor of Science in Computer Science (BSCS)',
            'BSEMC' => 'Bachelor of Science in Entertainment and Multimedia Computing (BSEMC)',
            'BSIS' => 'Bachelor of Science in Information Systems (BSIS)',
        ];
        $progTitle = $progTitles[$prog] ?? $prog;

        $appStmt = $this->pdo->prepare('SELECT application_id, stage FROM applications WHERE program_code = ? ORDER BY application_id ASC LIMIT 1');
        $appStmt->execute([$prog]);
        $appRow = $appStmt->fetch(PDO::FETCH_ASSOC) ?: ['application_id' => 0, 'stage' => 'GP'];
        $appId = (int) $appRow['application_id'];
        $stage = strtoupper((string) ($appRow['stage'] ?? 'GP'));
        $stageLabel = match ($stage) {
            'GR' => 'GOVERNMENT RECOGNITION',
            'RENEWAL' => 'RENEWAL OF PERMIT',
            default => 'INITIAL PERMIT',
        };

        $engine = new \App\Domain\InstrumentEngineService($this->pdo);
        $rows = $appId > 0 ? $engine->listInstrumentRows($appId) : [];
        $ctx = $engine->listStreamlinedExportContext($prog);
        $bySec = $ctx['by_section'];
        $findingsBySec = $ctx['findings_by_section'];

        $tree = (new V4EvaluationService($this->pdo))->getProgramEvaluationTree($prog);
        $overallPct = (float) ($tree['program_pct'] ?? 0);

        $progBtns = '';
        foreach (V4EvaluationService::PROGRAMS as $p) {
            $cls = $p === $prog ? 'btn-acts btn-acts-primary btn-acts-sm' : 'btn-acts btn-acts-outline btn-acts-sm';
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
            . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . $prog . '">&larr; Back to Evaluation Tool</a>'
            . '<span class="print-toolbar-label">Program:</span>'
            . '<div class="print-prog-switch">' . $progBtns . '</div>'
            . '</div>'
            . '<div class="print-toolbar-right">'
            . $layoutControls
            . '<span class="print-hint-pill" data-print-layout-badge>Folio (8.5&quot; x 13&quot;) &bull; Landscape</span>'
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
            $areaLbl = LayoutView::e(V4EvaluationService::officialAreaLabel((string) ($sec['section_code'] ?? '')));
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
        $evaluators = V4EvaluationService::programEvaluators($prog);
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

        return LayoutView::render('Print / Preview Official Evaluation Tool — ' . $prog, $sheet, $session);
    }

    /**
     * Physical Printing Toolkit: Binder Covers, Master TOC, Per-Criterion Title & TOC Pages, Spine Labels, and Divider Tabs.
     *
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function renderBinderToolkit(array $session, array $query): string
    {
        $prog = strtoupper(trim((string) ($query['program'] ?? 'BSCS')));
        if (!in_array($prog, V4EvaluationService::PROGRAMS, true)) {
            $prog = 'BSCS';
        }
        $part = strtoupper(trim((string) ($query['part'] ?? 'PART_I')));
        if (!in_array($part, ['PART_I', 'PART_II'], true)) {
            $part = 'PART_I';
        }
        $binderFilter = strtolower(trim((string) ($query['binder_filter'] ?? 'all')));
        if (!in_array($binderFilter, ['all', 'missing', 'in_binder'], true)) {
            $binderFilter = 'all';
        }

        $eval = new V4EvaluationService($this->pdo);
        $tree = $eval->getProgramEvaluationTree($prog);
        $delivsBySec = $tree['deliverables_by_section'] ?? [];
        $partData = $tree['parts'][$part] ?? ['label' => ($part === 'PART_I' ? 'Part I: General Requirements' : 'Part II: Program Requirements'), 'rows' => []];
        $partLabel = $part === 'PART_I' ? 'Part I: General Requirements' : 'Part II: Program Requirements';
        $volLabel = $part === 'PART_I' ? 'Binder Vol. I — Institutional & General Requirements' : 'Binder Vol. II — ' . $prog . ' Program Requirements';
        $progTitles = [
            'BSCS' => 'Bachelor of Science in Computer Science (BSCS)',
            'BSEMC' => 'Bachelor of Science in Entertainment and Multimedia Computing (BSEMC)',
            'BSIS' => 'Bachelor of Science in Information Systems (BSIS)',
        ];
        $progInstitutes = [
            'BSCS' => 'IICT',
            'BSEMC' => 'IICT',
            'BSIS' => 'IICT',
        ];
        $progTitle = $progTitles[$prog] ?? $prog;
        $progInst = $progInstitutes[$prog] ?? 'IICT';
        $docCode = 'ACTS-RQAT-' . $prog . '-' . ($part === 'PART_I' ? 'PT1' : 'PT2') . '-001';
        $volHeading = $prog . ' ' . ($part === 'PART_I' ? 'VOLUME I' : 'VOLUME II');
        $partUpper = strtoupper($partLabel);
        $toolkitHeaderLine = $prog . ' PHYSICAL PRINTING TOOLKIT &mdash; ' . $partUpper;
        $docCode = 'ACTS-RQAT-' . $prog . '-' . ($part === 'PART_I' ? 'PT1' : 'PT2') . '-001';
        $volHeading = $prog . ' ' . ($part === 'PART_I' ? 'VOLUME I' : 'VOLUME II');
        $partUpper = strtoupper($partLabel);
        $toolkitHeaderLine = $prog . ' PHYSICAL PRINTING TOOLKIT &mdash; ' . $partUpper;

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
                'area_label' => V4EvaluationService::officialAreaLabel((string) $row['section_code']),
                'title' => (string) $row['title'],
                'governing_basis' => (string) ($row['governing_basis'] ?? ''),
                'total_count' => $secTotal,
                'in_binder_count' => $secInBinder,
                'items' => $filtered,
            ];
        }

        $progBtns = '';
        foreach (V4EvaluationService::PROGRAMS as $p) {
            $cls = $p === $prog ? 'btn-acts btn-acts-primary btn-acts-sm' : 'btn-acts btn-acts-outline btn-acts-sm';
            $progBtns .= '<a class="' . $cls . '" href="/binder-kit/print?program=' . $p . '&amp;part=' . $part . '&amp;binder_filter=' . $binderFilter . '">' . $p . '</a>';
        }
        $partBtns = '';
        foreach (['PART_I' => 'Part I Binder', 'PART_II' => 'Part II Binder'] as $pk => $pLbl) {
            $cls = $pk === $part ? 'btn-acts btn-acts-primary btn-acts-sm' : 'btn-acts btn-acts-outline btn-acts-sm';
            $partBtns .= '<a class="' . $cls . '" href="/binder-kit/print?program=' . $prog . '&amp;part=' . $pk . '&amp;binder_filter=' . $binderFilter . '">' . $pLbl . '</a>';
        }
        $filterBtns = '';
        foreach (['all' => 'All Items', 'missing' => 'Missing Only', 'in_binder' => 'In Binder Only'] as $fk => $fLbl) {
            $cls = $fk === $binderFilter ? 'btn-acts btn-acts-primary btn-acts-sm' : 'btn-acts btn-acts-outline btn-acts-sm';
            $filterBtns .= '<a class="' . $cls . '" href="/binder-kit/print?program=' . $prog . '&amp;part=' . $part . '&amp;binder_filter=' . $fk . '">' . $fLbl . '</a>';
        }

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
            . '<a class="btn-acts btn-acts-outline btn-acts-sm" href="/evaluation-tool?program=' . $prog . '">&larr; Back to Evaluation Tool</a>'
            . '<span class="print-toolbar-label">Program:</span><div class="print-prog-switch">' . $progBtns . '</div>'
            . '<span class="print-toolbar-label">Binder:</span><div class="print-prog-switch">' . $partBtns . '</div>'
            . '<span class="print-toolbar-label">Show:</span><div class="print-prog-switch">' . $filterBtns . '</div>'
            . '</div>'
            . '<div class="print-toolbar-right">'
            . $layoutControls
            . '<span class="print-hint-pill" data-print-layout-badge>Folio (8.5&quot; x 13&quot;) &bull; Portrait</span>'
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
            . '<div class="binder-vol-sub">' . LayoutView::e($progTitle) . ' &bull; AY 2027&ndash;2028 Initial GP Filing</div>'
            . '</div>'
            . '<table class="ched-eval-table binder-kpi-table"><thead><tr>'
            . '<th>TOTAL SECTIONS</th><th>TOTAL EXHIBITS</th><th>IN BINDER</th><th>TARGET AUTHORITY</th>'
            . '</tr></thead><tbody><tr>'
            . '<td class="binder-center"><strong>' . count($sections) . '</strong></td>'
            . '<td class="binder-center"><strong>' . $totalItems . '</strong></td>'
            . '<td class="binder-center"><strong>' . $inBinderCount . ' / ' . $totalItems . ' (' . $binderPct . '%)</strong></td>'
            . '<td class="binder-center"><strong>AY 2027&ndash;2028 GP</strong></td>'
            . '</tr></tbody></table>'
            . '<div class="binder-ctrl-notice"><strong>Document Control Notice:</strong> Document Code: ' . LayoutView::e($docCode)
            . ' &nbsp;|&nbsp; Rev. 00 &nbsp;|&nbsp; CONTROLLED COPY &nbsp;|&nbsp; CHED-NCR Ref. No. 2026-11-16684 &nbsp;|&nbsp; Internal Gate: January 9, 2027 &nbsp;|&nbsp; CHED Hard-Stop: January 27, 2027</div>'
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
                . '<th class="binder-center" data-base-width="' . $masterW['tab'] . '" style="width:' . $masterW['tab'] . '%">Tab</th>'
                . '<th class="binder-center" data-base-width="' . $masterW['code'] . '" style="width:' . $masterW['code'] . '%">Section Code</th>'
                . '<th data-binder-primary-col="1" data-base-width="' . $masterW['title'] . '" style="width:' . $masterW['title'] . '%">Part / Area Criterion</th>'
                . '<th class="binder-center" data-base-width="' . $masterW['filed'] . '" style="width:' . $masterW['filed'] . '%">Filed</th>'
                . '<th class="binder-center binder-inbinder-col" data-base-width="' . $masterW['in_binder'] . '" style="width:' . $masterW['in_binder'] . '%">In Binder</th>'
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
                    . '<th class="binder-center" data-base-width="' . $secW['num'] . '" style="width:' . $secW['num'] . '%">#</th>'
                    . '<th class="binder-center binder-inbinder-col" data-base-width="' . $secW['in_binder'] . '" style="width:' . $secW['in_binder'] . '%">In Binder</th>'
                    . '<th class="binder-center" data-base-width="' . $secW['code'] . '" style="width:' . $secW['code'] . '%">Doc / Task Code</th>'
                    . '<th data-binder-primary-col="1" data-base-width="' . $secW['req'] . '" style="width:' . $secW['req'] . '%">Requirement / Exhibit &amp; Description</th>'
                    . '<th class="binder-center" data-base-width="' . $secW['pic'] . '" style="width:' . $secW['pic'] . '%">Lead PIC</th>'
                    . '<th class="binder-center ched-status-tag" data-base-width="' . $secW['status'] . '" style="width:' . $secW['status'] . '%">Status</th>'
                    . '<th class="binder-center binder-qr-col" data-base-width="' . $secW['qr'] . '" style="width:' . $secW['qr'] . '%">QR</th>'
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
                . '<th class="binder-center" style="width:50%">Left Tab Strip</th><th class="binder-center" style="width:50%">Right Tab Strip</th>'
                . '</tr></thead><tbody>' . $tabStripRows . '</tbody></table>'
                . '<div class="binder-timeline-note"><strong>Timeline Reminder:</strong> Asian Christian Technological School &amp; Colleges, Inc. (Est. 2008) &nbsp;|&nbsp; CHED-NCR Ref. No. 2026-11-16684 &nbsp;|&nbsp; Internal Gate: January 9, 2027 &nbsp;|&nbsp; CHED Hard-Stop: January 27, 2027</div>'
                . '</section>'
            )
            . '</div>';

        $sheet = '<div class="ched-print-wrap">'
            . $toolbar
            . '<div class="print-stage">'
            . '<div class="ched-print-sheet binder-kit-sheet is-paper-folio is-orient-portrait is-links-hidden" id="binder-kit-sheet" data-default-paper="folio" data-default-orientation="portrait">'
            . $coverPage
            . $masterTocPage
            . $sectionPages
            . $spinesAndTabsPage
            . '</div></div></div>';

        return LayoutView::render('Physical Printing Toolkit — ' . $prog . ' (' . $part . ')', $sheet, $session);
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
        if ($verifierHtml === '') {
            $verifierHtml = '<div class="binder-role-entry"><div class="binder-role-name">RQAT STEERING COMMITTEE</div><div class="binder-role-title">Independent QA &amp; Document Control Verification</div></div>';
        }

        return '<table class="ched-eval-table binder-approval-table"><thead><tr>'
            . '<th class="binder-left" style="width:13%">Action</th>'
            . '<th class="binder-left" style="width:45%">Accountable Institutional Role</th>'
            . '<th class="binder-center" style="width:27%">Signature</th>'
            . '<th class="binder-center" style="width:15%">Date Signed</th>'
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
    public function renderPrintTracker(array $session, array $query): string
    {
        $svc = new V4TrackerService($this->pdo);
        $data = $svc->listForTracker((int) $session['officer_id'], $session['roles'] ?? [], $query);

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
                    $pts += V4TrackerService::statusPoints((string) ($it['v4_status'] ?? 'Not Started'));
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
                    $ptsRow = number_format(V4TrackerService::statusPoints($status), 2);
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

        return LayoutView::render('Print / Preview Personal Checklist — ' . $picName, $html, $session);
    }

    /**
     * Shared Paper Size (Short/Folio), Orientation (Portrait/Landscape), and Detail Visibility controls.
     *
     * @param array<int, array{attr: string, label: string, checked: bool}> $toggles
     */
    private function renderPrintLayoutControls(string $defaultPaper, string $defaultOrientation, array $toggles): string
    {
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

        $isFolio = $defaultPaper === 'folio';
        $isPort = $defaultOrientation === 'portrait';
        $pageSize = $isPort ? ($isFolio ? '8.5in 13in' : '8.5in 11in') : ($isFolio ? '13in 8.5in' : '11in 8.5in');

        return '<style id="dynamic-print-page-style">@page { size: ' . $pageSize . '; margin: 10mm; }</style>'
            . '<label class="print-filter-lbl"><span>Paper</span><select data-print-paper aria-label="Paper Size">' . $paperOpts . '</select></label>'
            . '<label class="print-filter-lbl"><span>Orientation</span><select data-print-orientation aria-label="Orientation">' . $orientOpts . '</select></label>'
            . '<details class="print-customize-menu">'
            . '<summary class="btn-acts btn-acts-outline btn-acts-sm">Customize Details</summary>'
            . '<div class="print-customize-popover">' . $toggleItems . '</div>'
            . '</details>';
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
            $tracker = new V4TrackerService($this->pdo);
            $eval = new V4EvaluationService($this->pdo);

            return match ($path) {
                '/api/tracker/update' => ['status' => 200, 'json' => ['ok' => true] + $tracker->updateDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)],
                '/api/tracker/transition' => ['status' => 200, 'json' => ['ok' => true] + $tracker->transitionDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)],
                '/api/tracker/create' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->createDeliverable($oid, $roles, $input)]],
                '/api/tracker/archive' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->archiveDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/restore' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->restoreDeliverable((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/edit-structure' => ['status' => 200, 'json' => ['ok' => true, 'deliverable' => $tracker->editDeliverableStructure((int) ($input['deliverable_id'] ?? 0), $oid, $roles, $input)]],
                '/api/tracker/binder-check' => ['status' => 200, 'json' => ['ok' => true] + $tracker->setBinderCheck((int) ($input['deliverable_id'] ?? 0), (string) ($input['program_code'] ?? ''), !empty($input['in_binder']), $oid)],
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
                '/api/evaluation/section/update' => ['status' => 200, 'json' => ['ok' => true, 'section' => $eval->updateSection((int) ($input['section_id'] ?? 0), $roles, $input)]],
                '/api/presence/ping' => $this->handlePresencePing($session, (string) ($input['current_path'] ?? '/')),
                default => ['status' => 404, 'json' => ['ok' => false, 'error' => 'API endpoint not found.']],
            };
        } catch (RuntimeException $e) {
            $code = in_array((int) $e->getCode(), [400, 401, 403, 404, 409, 422], true) ? (int) $e->getCode() : 422;
            return ['status' => $code, 'json' => ['ok' => false, 'error' => $e->getMessage()]];
        } catch (\Throwable $e) {
            return ['status' => 500, 'json' => ['ok' => false, 'error' => 'Unexpected server error.']];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, json: array<string, mixed>}
     */
    private function handlePresencePing(array $session, string $currentPath): array
    {
        $pres = new V4PresenceService($this->pdo);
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
            $linksHtml = '<div class="col-stack-xs">' . $revLink . $finLink . '</div>';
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
        $transitionBtns = '';
        if ($status === 'Not Started') {
            $transitionBtns = '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Drafting" data-mode="transition">Start Drafting &rarr;</button>';
        } elseif ($status === 'Drafting') {
            $transitionBtns = '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="transition">Submit for Review &rarr;</button>'
                . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Not Started" data-mode="transition">&larr; Reset</button>';
        } elseif ($status === 'For Review') {
            if ($canFinalize) {
                $transitionBtns .= '<button type="button" class="btn-acts btn-acts-success btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Finalized" data-mode="transition">Approve &amp; Finalize &#10003;</button>';
            }
            $backLabel = $isSteering && $this->viewerOfficerId !== $leadId ? '&larr; Return' : '&larr; Withdraw';
            $transitionBtns .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="Drafting" data-mode="transition">' . $backLabel . '</button>';
            if (!$canFinalize) {
                $transitionBtns .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="links">Edit Links</button>';
            }
        } elseif ($status === 'Finalized' && $isSteering) {
            $transitionBtns = '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-transition-row="' . $payloadAttr . '" data-target-status="For Review" data-mode="transition">&larr; Reopen</button>';
        }

        $pts = number_format(V4TrackerService::statusPoints($status), 2);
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
            . $transitionBtns
            . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-reassign-row="' . $payloadAttr . '">Request Reassign</button>'
            . $curationBtns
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
                $areaLbl = V4EvaluationService::officialAreaLabel($sCode);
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
