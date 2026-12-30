<?php

declare(strict_types=1);

namespace App\Http;

use App\Domain\ApplicationIntakeService;
use App\Domain\CommitteeWorkflowService;
use App\Domain\GovernanceExpiryService;
use App\Security\HttpGuard;
use RuntimeException;

final class WorkflowController
{
    public function __construct(
        private readonly CommitteeWorkflowService $workflow,
        private readonly GovernanceExpiryService $expiry,
        private readonly ApplicationIntakeService $intake
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showWorkspace(array $session, int $applicationId = 0, string $bannerHtml = ''): string
    {
        $apps = $this->intake->listApplicationsWithPayments();
        if ($applicationId <= 0 && $apps !== []) {
            $applicationId = (int) $apps[0]['application_id'];
        }
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $appOptions = '';
        foreach ($apps as $a) {
            $aid = (int) $a['application_id'];
            $sel = $aid === $applicationId ? ' selected' : '';
            $appOptions .= '<option value="' . $aid . '"' . $sel . '>'
                . LayoutView::e('#' . $aid . ' ' . $a['program_code'] . ' (' . $a['stage'] . ')')
                . '</option>';
        }

        $itemsHtml = '';
        $gate4Html = '';
        $botHtml = '';
        $expiryHtml = '';

        if ($applicationId > 0) {
            $readiness = $this->workflow->evaluateGate4Readiness($applicationId);
            $lockBadge = $readiness['gate4_locked']
                ? '<span class="badge badge-err">GATE 4 LOCKED</span>'
                : '<span class="badge badge-ok">GATE 4 ELIGIBLE</span>';
            $reasons = '';
            foreach ($readiness['blocking_reasons'] as $r) {
                $reasons .= '<li>' . LayoutView::e($r) . '</li>';
            }
            $gate4Html = '<p>' . $lockBadge . '</p>' . ($reasons !== '' ? '<ul>' . $reasons . '</ul>' : '');

            foreach ($this->workflow->listItems($applicationId) as $it) {
                $wid = (int) $it['workflow_item_id'];
                $itemsHtml .= '<tr>'
                    . '<td>' . LayoutView::e((string) $it['title']) . '</td>'
                    . '<td>' . LayoutView::e((string) $it['origin_unit']) . '</td>'
                    . '<td>Gate ' . (int) $it['current_gate'] . '</td>'
                    . '<td>' . LayoutView::e((string) $it['gate_status']) . '</td>'
                    . '<td>'
                    . '<form method="post" action="/workflow/advance" class="inline-form">'
                    . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                    . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
                    . '<input type="hidden" name="workflow_item_id" value="' . $wid . '">'
                    . '<button type="submit" class="btn btn-sm">Advance</button></form>'
                    . '</td></tr>';
            }

            foreach ($this->expiry->listBotItems($applicationId) as $b) {
                $botHtml .= '<li>' . LayoutView::e((string) $b['category'] . ': ' . (string) $b['item_title'] . ' [' . (string) $b['status'] . ']') . '</li>';
            }
            foreach ($this->expiry->evaluateExpiryAlerts($applicationId) as $ex) {
                $expiryHtml .= '<li>' . LayoutView::e((string) $ex['item_type'] . ' ' . (string) $ex['reference_no'] . ' — ' . (string) $ex['alert_tier']) . '</li>';
            }
        }

        $emptyHint = $applicationId <= 0
            ? '<div class="alert alert-warn">No program case found yet. <a href="/applications">Create a Program Application first</a>.</div>'
            : '';
        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Step 6 — 5-Gate Committee Approvals',
                'Create review deliverables, route them through independent committee reviewers (no self-review), and batch items for Board ratification.',
                'Next Step: Fix CHED Findings (CAPA)',
                '/capa' . ($applicationId > 0 ? '?application_id=' . $applicationId : '')
            )
            . LayoutView::caseStepBar($applicationId, 6)
            . $emptyHint
            . '<div class="card"><h1>5-Gate Committee Workflow &amp; Expiry Watch</h1>'
            . '<form method="get" action="/workflow" class="inline-form">'
            . '<label for="wf_app_id">Application</label>'
            . '<select id="wf_app_id" name="application_id">' . $appOptions . '</select>'
            . '<button type="submit" class="btn btn-secondary btn-sm">Switch</button>'
            . '</form>'
            . $gate4Html . '</div>'
            . '<div class="card"><h2>Create Workflow Deliverable</h2>'
            . '<form method="post" action="/workflow/items" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="wf_title">Title</label><input id="wf_title" name="title" type="text" required></div>'
            . '<div><label for="origin_unit">Origin Unit</label><select id="origin_unit" name="origin_unit"><option value="IICT">IICT</option><option value="IMPS">IMPS</option><option value="VPAA">VPAA</option><option value="OSAS">OSAS</option><option value="REGISTRAR">REGISTRAR</option><option value="MIS">MIS</option></select></div>'
            . '<div><label for="working_drive_url">Working Draft URL</label><input id="working_drive_url" name="working_drive_url" type="text"></div>'
            . '<div><button type="submit" class="btn">Create Item</button></div>'
            . '</form>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Title</th><th>Unit</th><th>Gate</th><th>Status</th><th>Action</th></tr></thead>'
            . '<tbody>' . $itemsHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>Omnibus BOT Batching &amp; Expiry Watch</h2>'
            . '<form method="post" action="/workflow/bot-expiry" class="grid-3">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="application_id" value="' . $applicationId . '">'
            . '<div><label for="bot_category">BOT Category</label><select id="bot_category" name="category"><option value="CURRICULUM">CURRICULUM</option><option value="TOSF">TOSF</option><option value="IPR">IPR</option><option value="FDP">FDP</option><option value="CAPEX">CAPEX</option><option value="LAC">LAC</option></select></div>'
            . '<div><label for="item_title">Item Title</label><input id="item_title" name="item_title" type="text"></div>'
            . '<div><label for="omnibus_resolution_no">Ratify Omnibus No.</label><input id="omnibus_resolution_no" name="omnibus_resolution_no" type="text"></div>'
            . '<div><button type="submit" class="btn">Save BOT / Expiry</button></div>'
            . '</form>'
            . ($botHtml !== '' ? '<ul>' . $botHtml . '</ul>' : '')
            . ($expiryHtml !== '' ? '<ul>' . $expiryHtml . '</ul>' : '')
            . '</div>';

        return LayoutView::render('Committee Workflow', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleCreateItem(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        $this->workflow->createItem(
            $appId,
            (string) ($post['title'] ?? ''),
            (string) ($post['origin_unit'] ?? 'IICT'),
            $actorId,
            [],
            (string) ($post['working_drive_url'] ?? '')
        );
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Workflow item created.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleAdvance(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PIC', 'MIS_ADMIN', 'PRESIDENT_BOT');
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);
        $itemId = (int) ($post['workflow_item_id'] ?? 0);

        try {
            $next = $this->workflow->advanceGate($itemId, $actorId, (string) ($post['remarks'] ?? ''));
            return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Advanced to Gate ' . $next . '.</div>')];
        } catch (RuntimeException $e) {
            return ['status' => 409, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>')];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleClearance(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'MIS_ADMIN');
        HttpGuard::requireStepUp($session);
        $actorId = HttpGuard::authenticatedOfficerId($session);
        $appId = (int) ($post['application_id'] ?? 0);

        try {
            $this->workflow->issueGate4Clearance($appId, $actorId);
            return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">Gate 4 Clearance issued.</div>')];
        } catch (RuntimeException $e) {
            return ['status' => 409, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>')];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleBotExpiry(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'CHAIRPERSON', 'CO_CHAIR_DEAN', 'SECRETARIAT', 'PRESIDENT_BOT', 'MIS_ADMIN');
        $appId = (int) ($post['application_id'] ?? 0);

        if (!empty($post['item_title'])) {
            $this->expiry->addBotItem($appId, (string) ($post['category'] ?? 'CURRICULUM'), (string) $post['item_title']);
        }
        if (!empty($post['omnibus_resolution_no'])) {
            $this->expiry->ratifyOmnibus($appId, (string) $post['omnibus_resolution_no']);
        }
        if (!empty($post['reference_no']) && !empty($post['expiry_date'])) {
            $this->expiry->addExpiryItem(
                $appId,
                (string) ($post['item_type'] ?? 'FSIC'),
                (string) $post['reference_no'],
                !empty($post['notarized']),
                (string) $post['expiry_date'],
                (string) ($post['notes'] ?? '')
            );
        }
        return ['status' => 200, 'html' => $this->showWorkspace($session, $appId, '<div class="alert alert-ok">BOT &amp; expiry records updated.</div>')];
    }
}
