<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\DeliverableWorkbenchService;
use App\Domain\GDriveSyncService;
use App\Security\HttpGuard;
use Throwable;

final class WorkbenchController
{
    public function __construct(
        private readonly DeliverableWorkbenchService $workbench,
        private readonly GDriveSyncService $gdrive
    ) {
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $query
     */
    public function showWorkbench(array $session, array $query, string $bannerHtml = ''): string
    {
        $tab = (string) ($query['tab'] ?? 'all');
        if (!in_array($tab, ['all', 'my', 'queue', 'quarantine'], true)) {
            $tab = 'all';
        }
        $ltrFilter = (string) ($query['ltr'] ?? '');
        $progFilter = (string) ($query['program'] ?? '');
        $search = trim((string) ($query['search'] ?? ''));
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $guide = LayoutView::screenGuide(
            '140-Deliverable PIC & QA Workbench',
            'Update your assigned LTR-001 to LTR-012 deliverables from For Review (raw editable file) to Finalized (locked Read-Only PDF with Google Drive Viewer access), resolve quarantined leaks, and run 1-click Committee Sign-Off without self-review.',
            'Back to Sprint Command Center',
            '/'
        );

        $tabLink = static function (string $key, string $label) use ($tab): string {
            $cls = $tab === $key ? 'subtab-link active' : 'subtab-link';
            return '<a class="' . $cls . '" href="/workbench?tab=' . $key . '">' . $label . '</a>';
        };
        $tabsHtml = '<div class="subtab-bar">'
            . $tabLink('all', 'All 140 Deliverables')
            . $tabLink('my', 'My LTR Checklist')
            . $tabLink('queue', 'For Review &rarr; Finalized Queue')
            . $tabLink('quarantine', 'Quarantined / Hygiene Leaks')
            . '</div>';

        if ($tab === 'quarantine') {
            $qFiles = $this->workbench->listQuarantinedFiles((string) ($query['hygiene'] ?? ''));
            $qRows = '';
            foreach ($qFiles as $qf) {
                $badge = $qf['hygiene_status'] === 'QUARANTINED'
                    ? '<span class="badge-err">Blocked</span>'
                    : '<span class="badge-warn">Legacy .doc</span>';
                $qRows .= '<tr>'
                    . '<td>' . $badge . '</td>'
                    . '<td><code>' . LayoutView::e((string) $qf['top_folder']) . '</code></td>'
                    . '<td><strong>' . LayoutView::e((string) $qf['file_name']) . '</strong><br><span class="muted">' . LayoutView::e((string) $qf['relative_path']) . '</span></td>'
                    . '<td>' . number_format((int) $qf['size_bytes']) . ' B</td>'
                    . '<td>' . LayoutView::e((string) $qf['hygiene_reason']) . '</td>'
                    . '</tr>';
            }
            $qTable = $qRows !== ''
                ? '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th scope="col">Severity</th><th scope="col">Folder</th><th scope="col">File Path</th><th scope="col">Size</th><th scope="col">Action Needed</th></tr></thead><tbody>' . $qRows . '</tbody></table></div>'
                : '<div class="alert alert-ok">Zero quarantined files or legacy .doc warnings remaining.</div>';
            $body = $bannerHtml . $guide . '<div class="card"><h1>Quarantined Files &amp; Legacy .doc Conversion Queue</h1>' . $tabsHtml . $qTable . '</div>';
            return LayoutView::render('140-Deliverable Workbench', $body, $session);
        }

        $rows = $this->workbench->listDeliverables([
            'tab' => $tab,
            'ltr' => $ltrFilter,
            'program' => $progFilter,
            'search' => $search,
        ], $session);

        $ltrOpts = '<option value="">All 12 Directives (LTR-001..012)</option>';
        for ($i = 1; $i <= 12; $i++) {
            $code = sprintf('ACTS-2026-LTR-%03d', $i);
            $sel = $ltrFilter === $code ? ' selected' : '';
            $ltrOpts .= '<option value="' . $code . '"' . $sel . '>' . $code . '</option>';
        }
        $filterBar = '<form method="get" action="/workbench" class="d-flex flex-wrap gap-2 align-items-end mb-3">'
            . '<input type="hidden" name="tab" value="' . LayoutView::e($tab) . '">'
            . '<div><label for="wb-ltr">Directive</label><select id="wb-ltr" name="ltr">' . $ltrOpts . '</select></div>'
            . '<div><label for="wb-prog">Program</label><select id="wb-prog" name="program"><option value="">All Programs</option>'
            . '<option value="BSCS"' . ($progFilter === 'BSCS' ? ' selected' : '') . '>BSCS</option>'
            . '<option value="BSEMC"' . ($progFilter === 'BSEMC' ? ' selected' : '') . '>BSEMC</option>'
            . '<option value="BSIS"' . ($progFilter === 'BSIS' ? ' selected' : '') . '>BSIS</option>'
            . '<option value="INSTITUTIONAL"' . ($progFilter === 'INSTITUTIONAL' ? ' selected' : '') . '>Institutional</option></select></div>'
            . '<div><label for="wb-search">Search Code / Finding</label><input id="wb-search" name="search" type="search" value="' . LayoutView::e($search) . '" placeholder="ACTS-HR-FM-001, OBTLP..."></div>'
            . '<div><button class="btn btn-sm" type="submit">Filter</button></div>'
            . '</form>';

        $trHtml = '';
        foreach ($rows as $r) {
            $id = (int) $r['deliverable_id'];
            $stage = (string) $r['stage'];
            $jointBadge = $r['joint_role_hint'] !== ''
                ? '<span class="badge-warn">Joint: ' . LayoutView::e((string) $r['joint_role_hint']) . '</span>'
                : '<span class="badge-neutral">Solo Lead</span>';
            $conflictBadge = $r['sync_status'] === 'SYNC_CONFLICT'
                ? ' <span class="badge-err">SYNC_CONFLICT</span>'
                : '';

            $trHtml .= '<tr>'
                . '<td><code>' . LayoutView::e((string) $r['ltr_code']) . ' ' . LayoutView::e((string) $r['item_code']) . '</code><br>'
                . '<strong>' . LayoutView::e((string) $r['doc_code']) . '</strong><br>'
                . '<span class="muted">' . LayoutView::e((string) $r['eval_citation']) . '</span></td>'
                . '<td><strong>' . LayoutView::e((string) $r['required_artifact']) . '</strong><br>'
                . '<span class="muted">' . LayoutView::e((string) $r['finding_summary']) . '</span><br>'
                . '<span>Lead: ' . LayoutView::e((string) $r['lead_name']) . '</span> ' . $jointBadge . $conflictBadge . '</td>'
                . '<td>'
                . '<form method="post" action="/workbench/update" class="d-flex flex-column gap-1">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="deliverable_id" value="' . $id . '">'
                . '<select name="stage" aria-label="Stage for ' . LayoutView::e((string) $r['deliverable_key']) . '">'
                . '<option value="DRAFT"' . ($stage === 'DRAFT' ? ' selected' : '') . '>Draft (For Review)</option>'
                . '<option value="SIGNED"' . ($stage === 'SIGNED' ? ' selected' : '') . '>Signed (Clean)</option>'
                . '<option value="GDRIVE"' . ($stage === 'GDRIVE' ? ' selected' : '') . '>Finalized (GDrive PDF)</option>'
                . '</select>'
                . '<input name="for_review_url" type="url" value="' . LayoutView::e((string) $r['for_review_url']) . '" placeholder="For Review/ raw link" aria-label="For Review URL">'
                . '<input name="finalized_url" type="url" value="' . LayoutView::e((string) $r['finalized_url']) . '" placeholder="Finalized/ PDF GDrive link" aria-label="Finalized PDF URL">'
                . '<label class="small"><input type="checkbox" name="wet_signed_physical" value="1"' . ((int) $r['wet_signed_physical'] === 1 ? ' checked' : '') . '> Wet-Signed Physical</label>'
                . '<button class="btn btn-sm" type="submit">Save</button>'
                . '</form></td>'
                . '<td>'
                . '<div>Gate <strong>' . (int) $r['current_gate'] . '/5</strong> &bull; <span class="badge-neutral">' . LayoutView::e($stage) . '</span></div>'
                . '<div class="muted small mb-1">Next Reviewer: ' . LayoutView::e((string) $r['next_reviewer_hint']) . '</div>'
                . '<form method="post" action="/workbench/signoff" class="d-flex gap-1 flex-wrap">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="deliverable_id" value="' . $id . '">'
                . '<button class="btn btn-sm" type="submit" name="decision" value="APPROVE">Approve Gate</button>'
                . '<button class="btn btn-secondary btn-sm" type="submit" name="decision" value="RETURN">Return</button>'
                . '</form></td>'
                . '</tr>';
        }

        $tableHtml = $trHtml !== ''
            ? '<div class="table-responsive"><table class="table table-sm table-hover align-top"><thead><tr><th scope="col">ID &amp; Citation</th><th scope="col">Deliverable &amp; PIC Handoff</th><th scope="col">Two-Folder Links &amp; Stage</th><th scope="col">5-Gate Review</th></tr></thead><tbody>' . $trHtml . '</tbody></table></div>'
            : '<div class="alert alert-ok">No deliverables match this filter.</div>';

        $body = $bannerHtml . $guide . '<div class="card"><h1>140-Deliverable PIC &amp; QA Workbench (' . count($rows) . ' shown)</h1>' . $tabsHtml . $filterBar . $tableHtml . '</div>';
        return LayoutView::render('140-Deliverable Workbench', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleUpdate(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        try {
            $this->workbench->updateDeliverable((int) ($post['deliverable_id'] ?? 0), $post, $session);
            return ['status' => 200, 'html' => $this->showWorkbench($session, [], '<div class="alert alert-ok">Deliverable updated.</div>')];
        } catch (Throwable $e) {
            $code = in_array((int) $e->getCode(), [403, 404, 422], true) ? (int) $e->getCode() : 400;
            return ['status' => $code, 'html' => $this->showWorkbench($session, [], '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>')];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleSignOff(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        try {
            $this->workbench->signOffGate(
                (int) ($post['deliverable_id'] ?? 0),
                $session,
                (string) ($post['decision'] ?? 'APPROVE'),
                (string) ($post['notes'] ?? '')
            );
            return ['status' => 200, 'html' => $this->showWorkbench($session, ['tab' => 'queue'], '<div class="alert alert-ok">Committee gate sign-off recorded.</div>')];
        } catch (Throwable $e) {
            $code = in_array((int) $e->getCode(), [403, 404, 422], true) ? (int) $e->getCode() : 400;
            return ['status' => $code, 'html' => $this->showWorkbench($session, ['tab' => 'queue'], '<div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div>')];
        }
    }

    /**
     * @param array<string, mixed> $session
     * @param array<string, mixed> $post
     * @return array{status: int, html: string}
     */
    public function handleSyncDrive(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        $res = $this->gdrive->syncIncremental();
        $cls = $res['ok'] ? 'alert-ok' : 'alert-warn';
        return ['status' => 200, 'html' => $this->showWorkbench($session, [], '<div class="alert ' . $cls . '">' . LayoutView::e($res['message']) . '</div>')];
    }
}
