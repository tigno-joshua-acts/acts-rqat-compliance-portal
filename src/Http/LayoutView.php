<?php
declare(strict_types=1);

namespace App\Http;

final class LayoutView
{
    public static function e(string $val): string
    {
        return htmlspecialchars($val, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    /**
     * @param array<string, mixed>|null $session
     * @param array<string, mixed>|null $cycleContext
     */
    public static function render(string $title, string $bodyHtml, ?array $session = null, ?array $cycleContext = null): string
    {
        $sidebar = '';
        $userBar = '';
        $cycleBanner = '';
        $cycleModal = '';
        $activeCycle = is_array($cycleContext['active'] ?? null) ? $cycleContext['active'] : null;
        $programs = is_array($cycleContext['programs'] ?? null) ? $cycleContext['programs'] : [
            ['program_code' => 'BSCS', 'program_name' => 'Bachelor of Science in Computer Science'],
            ['program_code' => 'BSEMC', 'program_name' => 'Bachelor of Science in Entertainment and Multimedia Computing'],
            ['program_code' => 'BSIS', 'program_name' => 'Bachelor of Science in Information Systems'],
        ];
        $allCycles = is_array($cycleContext['cycles'] ?? null) ? $cycleContext['cycles'] : [];
        $canManageCycles = !empty($cycleContext['can_manage']);

        if ($session !== null) {
            $csrf = self::e((string) $session['csrf_token']);
            $name = self::e((string) $session['full_name']);
            $roleTitle = self::e((string) ($session['institutional_title'] ?? 'Compliance Officer'));
            $stepAge = $session['step_up_age_seconds'] ?? null;
            $stepBadge = (is_int($stepAge) && $stepAge >= 0 && $stepAge <= 300)
                ? '<span class="badge-acts badge-ok">Step-Up Active</span>'
                : '<a class="popover-item-btn" href="/step-up"><span>Verify TOTP Step-Up</span><span class="badge-acts badge-warn">2FA</span></a>';
            $currentPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?: '/');
            $navLink = static function (string $href, string $label) use ($currentPath): string {
                $hrefPath = (string) (parse_url($href, PHP_URL_PATH) ?: '/');
                $isActive = $currentPath === $hrefPath;
                $cls = $isActive ? ' class="sidebar-active" aria-current="page"' : '';
                return '<a href="' . self::e($href) . '"' . $cls . '>' . $label . '</a>';
            };
            $isSteering = \App\Security\Rbac::isSteeringCommittee($session['roles'] ?? []);
            $sidebar = '<aside id="primary-sidebar" class="sidebar" aria-label="Primary">'
                . '<div class="sidebar-group">ACTS RQAT Workspace</div>'
                . $navLink('/', 'Dashboard')
                . $navLink('/tracker', 'Per-Person Tracker')
                . $navLink('/evaluation-tool', 'Evaluation Tool')
                . $navLink('/cycles', 'Compliance Cycles')
                . ($isSteering ? $navLink('/roster', 'Officer Roster') : '')
                . '<div class="sidebar-group sidebar-group-spaced">Print &amp; Toolkits</div>'
                . $navLink('/binder-kit/print', 'Physical Binder Kit')
                . $navLink('/instrument/print', 'Print Instrument')
                . '</aside>';

            $cycleSwitcherHtml = '';
            if ($activeCycle !== null && $allCycles !== []) {
                $activeId = (int) $activeCycle['cycle_id'];
                $stageLabel = \App\Domain\CycleService::stageLabel((string) ($activeCycle['stage'] ?? 'GP'));
                $cStatus = strtoupper((string) ($activeCycle['cycle_status'] ?? 'ACTIVE'));
                $dotCls = $cStatus === 'ACTIVE' ? '' : ' is-locked';
                $popItems = '';
                $firstActiveId = 0;
                foreach ($allCycles as $cy) {
                    $cid = (int) $cy['cycle_id'];
                    $cyStat = (string) $cy['cycle_status'];
                    if ($firstActiveId === 0 && $cyStat === 'ACTIVE') {
                        $firstActiveId = $cid;
                    }
                    $isCur = $cid === $activeId;
                    $cyStage = \App\Domain\CycleService::stageLabel((string) $cy['stage']);
                    $cyProgs = (string) ($cy['program_scope_csv'] ?: $cy['program_code']);
                    $hostLbl = empty($cy['part1_host_cycle_id']) ? 'Part I Host' : 'Inherits Part I';
                    $popItems .= '<button type="button" class="cycle-pop-item' . ($isCur ? ' is-active' : '') . '" data-switch-active-cycle="' . $cid . '" data-csrf="' . $csrf . '">'
                        . '<div><strong>' . self::e((string) $cy['academic_year'] . ' · ' . $cyStage) . '</strong>'
                        . '<div class="muted-sm">' . self::e($cyProgs . ' • ' . $hostLbl) . '</div></div>'
                        . '<span class="badge-acts ' . ($cyStat === 'ACTIVE' ? 'badge-ok' : 'badge-warn') . '">' . self::e($isCur ? 'Active' : $cyStat) . '</span>'
                        . '</button>';
                }
                $triggerLbl = (string) ($activeCycle['stage'] ?? 'GP') . ' ' . preg_replace('/^AY\s*/i', '', (string) ($activeCycle['academic_year'] ?? ''));
                $cycleSwitcherHtml = '<div class="popover-anchor">'
                    . '<button type="button" id="cycle-switcher-btn" class="cycle-trigger" data-popover-btn="cycle-switcher-popover" aria-expanded="false" aria-haspopup="true">'
                    . '<span class="cycle-dot' . $dotCls . '" aria-hidden="true"></span>'
                    . '<span>Cycle: ' . self::e(trim($triggerLbl)) . ' &#9662;</span></button>'
                    . '<div id="cycle-switcher-popover" class="popover-menu" hidden>'
                    . '<div class="popover-head"><span>Switch Compliance Cycle</span><a href="/cycles">Manage Cycles &rarr;</a></div>'
                    . $popItems
                    . '</div>'
                    . '<span id="cycle-switch-status" class="sr-only" role="status" aria-atomic="true"></span>'
                    . '</div>';

                if ($cStatus !== 'ACTIVE') {
                    $bannerCls = $cStatus === 'LOCKED' ? 'is-locked' : 'is-archived';
                    $bannerLabel = $cStatus === 'LOCKED' ? 'LOCKED — Read-Only Filing Record' : 'ARCHIVED — Historical Record';
                    $switchBtn = $firstActiveId > 0
                        ? '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-switch-active-cycle="' . $firstActiveId . '" data-csrf="' . $csrf . '">Switch to Active Cycle</button>'
                        : '';
                    $cycleBanner = '<div class="cycle-readonly-banner ' . $bannerCls . '" role="region" aria-label="Cycle Read-Only Notice">'
                        . '<div><strong>' . self::e($bannerLabel) . ':</strong> Editing, status changes, and binder toggles are disabled for ' . self::e((string) $activeCycle['cycle_title']) . '.</div>'
                        . $switchBtn
                        . '</div>';
                }
            }

            $shortName = explode(',', (string) $session['full_name'])[0];
            $userBar = '<div class="topbar-right">'
                . $cycleSwitcherHtml
                . '<div id="active-viewers-bar" class="active-viewers" data-presence-csrf="' . $csrf . '" aria-label="Active Viewers" aria-live="polite"></div>'
                . '<div class="popover-anchor">'
                . '<button type="button" id="user-menu-btn" class="user-trigger" data-popover-btn="user-menu-popover" aria-expanded="false" aria-haspopup="true">'
                . '<span>' . self::e($shortName) . ' &#9662;</span></button>'
                . '<div id="user-menu-popover" class="popover-menu is-narrow" hidden>'
                . '<div class="popover-head"><div><div>' . $name . '</div><div class="muted-sm">' . $roleTitle . '</div></div></div>'
                . $stepBadge
                . '<div class="popover-divider"></div>'
                . '<form method="post" action="/logout">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<button type="submit" class="popover-item-btn is-danger">Logout</button>'
                . '</form></div></div></div>';
        } else {
            $userBar = '<div class="topbar-right"><span class="topbar-context">CHED Compliance Workspace</span></div>';
        }

        $bodyCls = $session !== null ? '' : ' class="auth-page"';
        $navToggle = $session !== null
            ? '<button type="button" class="nav-toggle-btn" id="nav-toggle" aria-expanded="false" aria-controls="primary-sidebar">Menu</button>'
            : '';
        $subPrograms = $activeCycle !== null
            ? str_replace(',', ', ', (string) ($activeCycle['program_scope_csv'] ?: $activeCycle['program_code']))
            : 'BSCS, BSEMC & BSIS';
        $chedRef = ($activeCycle !== null && !empty($activeCycle['ched_ref_no']))
            ? (string) $activeCycle['ched_ref_no']
            : 'CHED-NCR Ref. No. 2026-11-16684';
        $gateStr = ($activeCycle !== null && !empty($activeCycle['internal_gate_date']))
            ? date('M j, Y', strtotime((string) $activeCycle['internal_gate_date'])) . ' Internal Gate'
            : 'Jan 9 Internal Gate';
        $hardStopDateStr = ($activeCycle !== null && !empty($activeCycle['ched_hard_stop_date']))
            ? date('M j, Y', strtotime((string) $activeCycle['ched_hard_stop_date'])) . ' CHED '
            : 'Jan 27, 2027 CHED ';

        $footerHtml = '<footer class="portal-footer">'
            . '<span>Asian Christian Technological School and Colleges, Inc. (Est. 2008) &bull; ' . self::e($chedRef) . '</span>'
            . '<span>Asia/Manila &bull; ' . self::e($gateStr) . ' &bull; ' . self::e($hardStopDateStr) . '<span class="nowrap">Hard-Stop</span></span>'
            . '</footer>';

        $shellBody = $session !== null
            ? '<div class="app-shell">' . $sidebar . '<div class="main-wrap">' . $cycleBanner . '<main id="main-content" class="main-content" tabindex="-1">' . $bodyHtml . '</main>' . $footerHtml . '</div></div>' . $cycleModal
            : '<main id="main-content" class="auth-main">' . $bodyHtml . '</main>' . $footerHtml;

        $pubDir = dirname(__DIR__, 2) . '/public/assets';
        $cssV = (int) @filemtime($pubDir . '/app.css');
        $jsV = (int) @filemtime($pubDir . '/app.js');

        $cycleChip = $activeCycle !== null
            ? '<span class="brand-cycle-chip">' . self::e((string) ($activeCycle['academic_year'] ?? '') . ' · ' . \App\Domain\CycleService::stageLabel((string) ($activeCycle['stage'] ?? 'GP'))) . '</span>'
            : '';

        return '<!DOCTYPE html><html lang="en"><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . self::e($title) . ' — ACTS Colleges RQAT Compliance Portal</title>'
            . '<link rel="icon" type="image/png" href="/assets/acts-seal.png">'
            . '<link rel="stylesheet" href="/assets/app.css?v=' . $cssV . '">'
            . '</head><body' . $bodyCls . '>'
            . '<a class="visually-hidden-focusable" href="#main-content">Skip to main content</a>'
            . '<header class="topbar"><div class="brand-lockup">' . $navToggle
            . '<img src="/assets/acts-seal.png" alt="Asian Christian Technological School and Colleges, Inc. Official Seal" class="brand-seal" width="34" height="34">'
            . '<div><div class="brand-title">ACTS RQAT Portal</div>'
            . '<div class="brand-sub">' . self::e($subPrograms) . '</div></div>'
            . $cycleChip . '</div>'
            . $userBar . '</header>'
            . $shellBody
            . '<script type="module" src="/assets/app.js?v=' . $jsV . '"></script>'
            . '</body></html>';
    }

    /**
     * Shared Create Compliance Cycle form used by both #modal-v5-cycles and /cycles.
     *
     * @param list<array<string, mixed>> $allCycles
     * @param list<array{program_code: string, program_name: string}> $programs
     */
    public static function renderCycleCreateForm(
        string $formId,
        string $prefix,
        array $allCycles,
        array $programs,
        string $defaultNextAy,
        string $csrf,
        bool $inModal = false
    ): string {
        $progOpts = '';
        $firstProg = 'BSCS';
        $hasBscs = false;
        foreach ($programs as $p) {
            if ((string) ($p['program_code'] ?? '') === 'BSCS') {
                $hasBscs = true;
                break;
            }
        }
        foreach ($programs as $idx => $p) {
            $pc = (string) ($p['program_code'] ?? '');
            if ($pc === '') {
                continue;
            }
            if (!$hasBscs && $idx === 0) {
                $firstProg = $pc;
            }
            $pn = (string) ($p['program_name'] ?? $pc);
            $sel = $pc === $firstProg ? ' selected' : '';
            $progOpts .= '<option value="' . self::e($pc) . '"' . $sel . '>' . self::e($pc . ' — ' . $pn) . '</option>';
        }
        $progOpts .= '<option value="INST_BATCH">INST_BATCH — Multi-Program Batch</option>';

        $srcOpts = '<option value="">— Start Empty (No Carry-Forward) —</option>';
        foreach ($allCycles as $cy) {
            $cid = (int) $cy['cycle_id'];
            $cAy = (string) $cy['academic_year'];
            $cStage = \App\Domain\CycleService::stageLabel((string) $cy['stage']);
            $cProgs = (string) ($cy['program_scope_csv'] ?: $cy['program_code']);
            $delivCnt = (int) ($cy['own_deliverable_count'] ?? 0);
            $srcOpts .= '<option value="' . $cid . '">' . self::e($cAy . ' • ' . $cStage . ' • ' . $cProgs . ' (' . $delivCnt . ' items)') . '</option>';
        }

        $p = self::e($prefix);
        $ayVal = self::e($defaultNextAy);
        $scopeChecks = '';
        foreach ($programs as $pr) {
            $pc = (string) $pr['program_code'];
            $checked = $pc === $firstProg ? ' checked' : '';
            $scopeChecks .= '<label class="program-scope-pill"><input type="checkbox" value="' . self::e($pc) . '" data-scope-check="' . $p . '-scope"' . $checked . '> ' . self::e($pc) . '</label>';
        }
        $stepTabs = '<div class="cycle-step-tabs" role="tablist">'
            . '<button type="button" class="cycle-step-tab is-active" data-cycle-step-go="1"><span class="cycle-step-num">1</span>Identity &amp; Program Scope</button>'
            . '<button type="button" class="cycle-step-tab" data-cycle-step-go="2"><span class="cycle-step-num">2</span>Part I Inheritance &amp; Preview</button>'
            . '</div>';

        return '<form id="' . self::e($formId) . '" data-api-form="/api/cycles/create" class="stack-form">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div class="alert alert-err" data-wiz-err hidden></div>'
            . $stepTabs
            . '<div data-cycle-step-panel="1" class="stack-form">'
            . '<div class="v5-form-section">'
            . '<h4 class="v5-form-section-title">Cycle Identity &amp; Program Scope</h4>'
            . '<div class="form-grid-2">'
            . '<div class="form-field"><label for="' . $p . '-ay">Academic Year</label><input id="' . $p . '-ay" type="text" name="academic_year" value="' . $ayVal . '" placeholder="' . $ayVal . '" required></div>'
            . '<div class="form-field"><label for="' . $p . '-stage">CHED Application Stage</label><select id="' . $p . '-stage" name="stage"><option value="GP">Initial GP</option><option value="RENEWAL" selected>Permit Renewal</option><option value="GR">Government Recognition</option></select></div>'
            . '</div>'
            . '<div class="form-field"><label for="' . $p . '-title">Cycle Title</label><input id="' . $p . '-title" type="text" name="cycle_title" placeholder="e.g., ' . $ayVal . ' ' . self::e($firstProg) . ' Permit Renewal" required></div>'
            . '<div class="form-grid-2">'
            . '<div class="form-field"><label for="' . $p . '-prog">Primary Program Code</label><select id="' . $p . '-prog" name="program_code" data-sync-scope="' . $p . '-scope">' . $progOpts . '</select></div>'
            . '<div class="form-field"><label id="' . $p . '-scope-lbl">Included Programs (Multi-Select)</label>'
            . '<input id="' . $p . '-scope" type="hidden" name="program_scope_csv" value="' . self::e($firstProg) . '">'
            . '<div class="program-scope-pills" role="group" aria-labelledby="' . $p . '-scope-lbl" data-scope-group="' . $p . '-scope">' . $scopeChecks . '</div></div>'
            . '</div>'
            . '</div>'
            . '<div class="v5-form-section">'
            . '<h4 class="v5-form-section-title">CHED Reference &amp; Gate Deadlines</h4>'
            . '<div class="form-grid-3">'
            . '<div class="form-field"><label for="' . $p . '-ref">CHED-NCR Reference No.</label><input id="' . $p . '-ref" type="text" name="ched_ref_no" placeholder="e.g., 2027-08-19042"></div>'
            . '<div class="form-field"><label for="' . $p . '-gate">Internal Gate Date</label><input id="' . $p . '-gate" type="date" name="internal_gate_date"></div>'
            . '<div class="form-field"><label for="' . $p . '-hard">CHED Hard-Stop Date</label><input id="' . $p . '-hard" type="date" name="ched_hard_stop_date"></div>'
            . '</div>'
            . '</div>'
            . '<div class="v5-modal-footer"><span class="muted-sm">Step 1 of 2</span><div class="v5-modal-footer-right">'
            . ($inModal ? '<button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button>' : '')
            . '<button type="button" class="btn-acts btn-acts-primary" data-cycle-step-go="2">Next: Inheritance &amp; Preview &rarr;</button></div></div>'
            . '</div>'
            . '<div data-cycle-step-panel="2" class="stack-form" hidden>'
            . '<div class="v5-guidance-box"><strong>Part I Inheritance &amp; Carry-Forward:</strong> Choose whether this cycle inherits shared institutional criteria (1.1&ndash;1.13) and optionally clone deliverables from a prior cycle.</div>'
            . '<div class="v5-form-section">'
            . '<h4 class="v5-form-section-title">Institutional Part I &amp; Deliverable Cloning</h4>'
            . '<input type="hidden" name="inherit_part1" value="0">'
            . '<label class="print-cover-toggle"><input id="' . $p . '-inherit" type="checkbox" name="inherit_part1" value="1" checked> Inherit Part I (Institutional Criteria 1.1&ndash;1.13) from existing cycle in the same Academic Year</label>'
            . '<div class="form-field"><label for="' . $p . '-src">Carry Forward Deliverables From (Optional)</label><select id="' . $p . '-src" name="source_cycle_id" data-preview-target="' . $p . '-preview">' . $srcOpts . '</select></div>'
            . '<div id="' . $p . '-preview" class="cycle-preview-box" role="status">Select a source cycle to preview how many deliverables will be cloned (reset to Not Started with Prior Cycle Ref PDF).</div>'
            . '</div>'
            . '<div class="v5-modal-footer"><span class="muted-sm">Step 2 of 2</span><div class="v5-modal-footer-right">'
            . '<button type="button" class="btn-acts btn-acts-outline" data-cycle-step-go="1">&larr; Back</button>'
            . '<button type="submit" class="btn-acts btn-acts-primary">Create Compliance Cycle</button></div></div>'
            . '</div>'
            . '</form>';
    }

    /**
     * @param list<array<string, mixed>> $allCycles
     * @param array<string, mixed> $activeCycle
     * @param list<array{program_code: string, program_name: string}> $programs
     */
    private static function renderCycleManagementModal(array $allCycles, array $activeCycle, array $programs, string $csrf): string
    {
        $activeId = (int) ($activeCycle['cycle_id'] ?? 0);
        $defaultNextAy = \App\Domain\CycleService::nextAcademicYear((string) ($activeCycle['academic_year'] ?? ''));
        $codeById = [];
        foreach ($allCycles as $cy) {
            $codeById[(int) $cy['cycle_id']] = (string) ($cy['cycle_code'] ?? ('CYC-' . (int) $cy['cycle_id']));
        }

        $hostOpts = '';
        $targetOpts = '';
        $cycleRows = '';
        foreach ($allCycles as $cy) {
            $cid = (int) $cy['cycle_id'];
            $cTitle = (string) $cy['cycle_title'];
            $cCode = (string) ($cy['cycle_code'] ?? '');
            $cAy = (string) $cy['academic_year'];
            $cStage = \App\Domain\CycleService::stageLabel((string) $cy['stage']);
            $cStat = (string) $cy['cycle_status'];
            $cProgs = (string) ($cy['program_scope_csv'] ?: $cy['program_code']);
            $delivCnt = (int) ($cy['own_deliverable_count'] ?? 0);
            $sharedCnt = (int) ($cy['shared_part1_count'] ?? 0);
            $hostId = isset($cy['part1_host_cycle_id']) && (int) $cy['part1_host_cycle_id'] > 0 ? (int) $cy['part1_host_cycle_id'] : null;

            if ($cStat === 'ACTIVE') {
                if ($hostId === null) {
                    $hostOpts .= '<option value="' . $cid . '">' . self::e($cAy . ' • ' . $cCode . ' (' . $cTitle . ')') . '</option>';
                }
                $targetOpts .= '<option value="' . $cid . '">' . self::e($cAy . ' • ' . $cCode . ' (' . $cTitle . ')') . '</option>';
            }

            $isDef = (int) ($cy['is_default'] ?? 0) === 1;
            $isCur = $cid === $activeId;
            $defBadge = $isDef ? ' <span class="badge-acts badge-ok">Default</span>' : '';
            $curBadge = $isCur ? ' <span class="badge-acts badge-info">Viewing</span>' : '';
            $part1Badge = $hostId === null
                ? '<span class="badge-acts badge-info">Part I Host</span>'
                : '<span class="badge-acts">Inherits Part I &bull; ' . self::e($codeById[$hostId] ?? ('#' . $hostId)) . '</span>';
            $dateBits = [];
            if (!empty($cy['internal_gate_date'])) {
                $dateBits[] = 'Gate ' . (string) $cy['internal_gate_date'];
            }
            if (!empty($cy['ched_hard_stop_date'])) {
                $dateBits[] = 'Hard-Stop ' . (string) $cy['ched_hard_stop_date'];
            }
            $dateMeta = $dateBits !== [] ? ' &bull; ' . implode(' &bull; ', $dateBits) : '';
            $hostAttr = $hostId === null ? '1' : '0';

            $actions = '';
            if (!$isCur) {
                $actions .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-switch-active-cycle="' . $cid . '" data-csrf="' . $csrf . '">Switch</button>';
            }
            if ($cStat === 'ACTIVE') {
                if (!$isDef) {
                    $actions .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-cycle-default="' . $cid . '" data-csrf="' . $csrf . '">Set Default</button>';
                }
                $actions .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-cycle-status-btn="' . $cid . ':LOCKED" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Lock</button>';
                $actions .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-cycle-status-btn="' . $cid . ':ARCHIVED" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Archive</button>';
            } else {
                $actions .= '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-cycle-status-btn="' . $cid . ':ACTIVE" data-cycle-count="' . $delivCnt . '" data-is-part1-host="' . $hostAttr . '" data-csrf="' . $csrf . '">Reopen</button>';
            }
            $itemCol = $sharedCnt > 0 ? ($delivCnt . ' own + ' . $sharedCnt . ' Part I') : (string) $delivCnt;
            $cycleRows .= '<tr>'
                . '<td><strong>' . self::e($cTitle) . '</strong>' . $defBadge . $curBadge
                . '<div class="muted-sm">' . self::e($cAy . ' • ' . $cStage . ' • ' . $cProgs) . $dateMeta . '</div>'
                . '<div class="mt-xs">' . $part1Badge . '</div></td>'
                . '<td class="num-cell">' . self::e($itemCol) . '</td>'
                . '<td><span class="badge-acts ' . ($cStat === 'ACTIVE' ? 'badge-ok' : 'badge-warn') . '">' . self::e($cStat) . '</span></td>'
                . '<td class="row-actions-wrap">' . $actions . '</td>'
                . '</tr>';
        }

        $transferHtml = ($hostOpts !== '' && $targetOpts !== '')
            ? '<details class="cycle-transfer-panel"><summary>Transfer Part I (Institutional) Host Ownership</summary>'
                . '<form id="form-v5-transfer-part1" data-api-form="/api/cycles/transfer-part1" class="stack-form mt-xs">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<div class="alert alert-err" data-wiz-err hidden></div>'
                . '<p class="muted-sm">Move shared Part I institutional deliverables and section states to another active cycle in the same Academic Year before locking the current host.</p>'
                . '<div class="form-grid-2">'
                . '<div class="form-field"><label for="cy-xfer-from">From Current Part I Host</label><select id="cy-xfer-from" name="from_cycle_id">' . $hostOpts . '</select></div>'
                . '<div class="form-field"><label for="cy-xfer-to">To Target Active Cycle</label><select id="cy-xfer-to" name="to_cycle_id">' . $targetOpts . '</select></div>'
                . '</div>'
                . '<div><button type="submit" class="btn-acts btn-acts-outline btn-acts-sm">Transfer Part I Ownership</button></div>'
                . '</form></details>'
            : '';

        return '<div class="modal-backdrop" id="modal-v5-cycles" role="dialog" aria-modal="true" aria-labelledby="modal-v5-cycles-title" hidden>'
            . '<div class="modal-card modal-card-wide">'
            . '<div class="modal-head"><div><h3 id="modal-v5-cycles-title">Compliance Cycles (GP / Renewal / GR)</h3>'
            . '<p class="modal-sub">Switch active cycles, create new Academic Year or program filings, transfer Part I host ownership, or lock completed cycles.</p></div>'
            . '<div class="row-actions-wrap"><a href="/cycles" class="btn-acts btn-acts-outline btn-acts-sm">Open Full Cycles Workspace &rarr;</a>'
            . '<button type="button" class="modal-close" data-close-modal aria-label="Close">&times;</button></div></div>'
            . '<div class="modal-body">'
            . '<div id="cycle-modal-alert" class="alert alert-err" role="alert" hidden></div>'
            . '<div class="table-responsive-wrap mb-md"><table class="data-table"><thead><tr><th>Cycle &amp; Part I Ownership</th><th>Items</th><th>Status</th><th>Actions</th></tr></thead><tbody>' . $cycleRows . '</tbody></table></div>'
            . $transferHtml
            . self::renderCycleCreateForm('form-v5-create-cycle', 'cy', $allCycles, $programs, $defaultNextAy, $csrf, true)
            . '</div></div></div>';
    }

    public static function v4GuideBanner(string $why, string $what, string $how): string
    {
        return '<details class="ux-guide-banner" aria-label="Quick Guide">'
            . '<summary class="ux-guide-summary"><span class="ux-guide-summary-title">Quick Guide</span>'
            . '<span class="ux-guide-summary-hint">' . self::e($why) . '</span>'
            . '<span class="ux-guide-toggle-lbl">How it works &blacktriangledown;</span></summary>'
            . '<div class="ux-guide-grid">'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">Why you&#39;re here</span><span class="ux-guide-txt">' . self::e($why) . '</span></div>'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">What you can do</span><span class="ux-guide-txt">' . self::e($what) . '</span></div>'
            . '<div class="ux-guide-col"><span class="ux-guide-lbl">How it works (1-2-3)</span><span class="ux-guide-txt">' . self::e($how) . '</span></div>'
            . '</div></details>';
    }

    public static function screenGuide(string $heading, string $whatItDoes, string $nextLabel = '', string $nextUrl = ''): string
    {
        $nextHtml = ($nextLabel !== '' && $nextUrl !== '')
            ? ' <a class="btn btn-sm" href="' . self::e($nextUrl) . '">' . self::e($nextLabel) . ' &rarr;</a>'
            : '';
        return '<div class="screen-guide"><strong>Screen Guide: ' . self::e($heading) . '</strong> '
            . '<span>' . self::e($whatItDoes) . '</span>' . $nextHtml . '</div>';
    }

    public static function personChip(string $fullName, string $subtitle = ''): string
    {
        $clean = trim($fullName);
        if ($clean === '') {
            $clean = 'Unassigned';
        }
        $initials = '';
        if (str_contains($clean, ',')) {
            [$last, $first] = array_pad(explode(',', $clean, 2), 2, '');
            $initials = strtoupper(substr(trim($first), 0, 1) . substr(trim($last), 0, 1));
        } else {
            $parts = preg_split('/\s+/', $clean) ?: [];
            $initials = strtoupper(substr((string) ($parts[0] ?? 'U'), 0, 1) . substr((string) ($parts[1] ?? ''), 0, 1));
        }
        $subHtml = $subtitle !== '' ? '<div class="muted-sm">' . self::e($subtitle) . '</div>' : '';
        return '<div class="person-chip"><span class="person-avatar" aria-hidden="true">' . self::e($initials) . '</span>'
            . '<div class="person-meta"><strong class="person-name">' . self::e($clean) . '</strong>' . $subHtml . '</div></div>';
    }
}
