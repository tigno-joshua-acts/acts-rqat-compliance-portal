<?php
declare(strict_types=1);

namespace App\Http;

use App\Domain\RosterRepository;
use App\Security\AuthService;
use App\Security\HttpGuard;
use RuntimeException;

final class RosterAdminController
{
    public function __construct(
        private readonly RosterRepository $roster,
        private readonly AuthService $auth
    ) {
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showRoster(array $session, string $bannerHtml = ''): string
    {
        $institutes = $this->roster->listInstitutes();
        $officers = $this->roster->listOfficersWithRoles();
        $pics = $this->roster->listPicMappings();
        $csrf = LayoutView::e((string) $session['csrf_token']);

        $canAdmin = \App\Security\V4Rbac::isSteeringCommittee($session['roles'] ?? []);

        $instHtml = '';
        foreach ($institutes as $inst) {
            $instHtml .= '<span class="badge-acts badge-neutral">' . LayoutView::e((string) $inst['code']) . ' &mdash; ' . LayoutView::e((string) $inst['name']) . '</span> ';
        }

        $rowsHtml = '';
        foreach ($officers as $off) {
            $oid = (int) $off['officer_id'];
            $rolesStr = implode(', ', $off['roles']);
            $conflictsStr = $off['dual_hat_conflict_keys'] !== [] ? implode(', ', $off['dual_hat_conflict_keys']) : 'None';
            $statusBadge = $off['is_active']
                ? ($off['credential_enabled'] ? '<span class="badge-acts badge-ok">Active</span>' : '<span class="badge-acts badge-warn">Pending Activation</span>')
                : '<span class="badge-acts badge-err">Deactivated</span>';

            $actionsHtml = '';
            if ($canAdmin && $off['is_active']) {
                $defaultLogin = (string) ($off['login_id'] ?? '');
                $actionsHtml = '<div class="action-btn-group">'
                    . '<form method="post" action="/roster/invite" class="inline-form">'
                    . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                    . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                    . '<input type="text" name="login_id" value="' . LayoutView::e($defaultLogin) . '" placeholder="personal.email@domain.com" required class="roster-login-input">'
                    . '<button type="submit" class="btn-acts btn-acts-primary btn-acts-sm">Issue Invite</button></form>'
                    . ($off['credential_enabled']
                        ? '<form method="post" action="/roster/reset-code" class="inline-form">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<input type="hidden" name="login_id" value="' . LayoutView::e($defaultLogin) . '">'
                        . '<button type="submit" class="btn-acts btn-acts-outline btn-acts-sm">15m Reset Code</button></form>'
                        : '')
                    . ($oid !== (int) $session['officer_id']
                        ? '<form method="post" action="/roster/deactivate" class="inline-form">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<button type="submit" class="btn-acts btn-acts-outline btn-acts-sm btn-acts-danger-outline">Deactivate</button></form>'
                        : '')
                    . '</div>';
            }

            $statusTxt = $off['is_active'] ? ($off['credential_enabled'] ? 'Active' : 'Pending') : 'Deactivated';
            $rowsHtml .= '<tr data-roster-row="1" data-role="' . LayoutView::e(strtolower($rolesStr)) . '" data-status="' . LayoutView::e(strtolower($statusTxt)) . '"><td>' . LayoutView::personChip((string) $off['full_name'], (string) $off['institutional_title']) . '</td>'
                . '<td><span class="badge-acts badge-info">' . LayoutView::e((string) ($off['institute_code'] ?? 'Institutional')) . '</span></td>'
                . '<td>' . LayoutView::e($rolesStr) . '</td>'
                . '<td><span class="mono-code">' . LayoutView::e($conflictsStr) . '</span></td>'
                . '<td>' . $statusBadge . '</td>'
                . '<td>' . $actionsHtml . '</td></tr>';
        }

        $picHtml = '';
        foreach ($pics as $p) {
            $areas = implode('; ', $p['assigned_areas']);
            $picHtml .= '<tr><td><span class="mono-code">' . LayoutView::e((string) $p['pic_code']) . '</span></td>'
                . '<td>' . LayoutView::personChip((string) $p['full_name']) . '</td>'
                . '<td><span class="mono-code">' . LayoutView::e((string) $p['letter_ref']) . '</span></td>'
                . '<td>' . LayoutView::e($areas) . '</td></tr>';
        }

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Officer Roster</h1>'
            . '<p class="page-subtitle">Manage committee roles, Active/Inactive access, dual-hat conflict protections, and zero-email invites or 2FA resets.</p></div>'
            . '<div class="header-actions">'
            . '<span class="badge-acts badge-info">' . count($officers) . ' Assigned Officers</span>'
            . '<span class="badge-acts badge-ok">&#10003; Saved</span>'
            . '</div></div>';

        $guide = LayoutView::v4GuideBanner(
            'Manage who has access to the portal, their committee role, and their LTR checklist code.',
            'View dual-hat protections, issue 48h activation links, generate 15m reset codes, or deactivate accounts.',
            '1. Review officer row • 2. Verify Step-Up if prompted • 3. Issue invite or reset code.'
        );

        $rosterToolbar = '<div class="roster-toolbar">'
            . '<div class="roster-filters">'
            . '<div class="roster-field"><label for="rf-status">Status</label><select id="rf-status"><option value="">All</option><option value="active">Active</option><option value="pending">Pending Activation</option><option value="deactivated">Deactivated</option></select></div>'
            . '<div class="roster-field"><label for="rf-search">Search Officer</label><input id="rf-search" type="search" placeholder="Name, title, or dual-hat key..."></div>'
            . '</div>'
            . '<div>' . $instHtml . '</div></div>';

        $body = $bannerHtml
            . $pageHeader
            . $guide
            . $rosterToolbar
            . '<section class="panel-card" aria-label="Officer Roster Table">'
            . '<div class="panel-header"><h2>Committee Roster &amp; Officer Accounts</h2></div>'
            . '<div class="table-responsive-wrap"><table id="roster-table" class="data-table"><thead><tr><th scope="col">Officer</th><th scope="col">Institute</th><th scope="col">Roles</th><th scope="col">Dual-Hat Keys</th><th scope="col">Status</th><th scope="col">Account Actions (Step-Up)</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table></div></section>'
            . '<section class="panel-card" aria-label="12 Institutional PIC Deliverable Mappings">'
            . '<div class="panel-header"><h2>12 Institutional PIC Deliverable Mappings</h2></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th scope="col">PIC Code</th><th scope="col">Officer</th><th scope="col">Directive Ref</th><th scope="col">Assigned Part I / Part II Deliverables</th></tr></thead>'
            . '<tbody>' . $picHtml . '</tbody></table></div></section>';

        return LayoutView::render('Officer Roster', $body, $session);
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleInvite(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN', 'SECRETARIAT', 'CHAIRPERSON');
        HttpGuard::requireFreshStepUp($session, 300);

        $actorId = HttpGuard::authenticatedOfficerId($session);
        $targetId = (int) ($post['officer_id'] ?? 0);
        $loginId = (string) ($post['login_id'] ?? '');
        $token = $this->auth->issueToken($targetId, $loginId, 'ACTIVATE', $actorId, 172800, $ip);
        $url = '/activate?token=' . $token;
        $banner = '<div class="alert alert-ok"><strong>One-Time Activation Link (valid 48h, zero email sent):</strong>'
            . '<div class="code-box" id="issued-code">' . LayoutView::e($url) . '</div>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-copy-target="issued-code">Copy Link</button></div>';
        return ['status' => 200, 'html' => $this->showRoster($session, $banner)];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleResetCode(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN');
        HttpGuard::requireFreshStepUp($session, 300);

        $actorId = HttpGuard::authenticatedOfficerId($session);
        $targetId = (int) ($post['officer_id'] ?? 0);
        $loginId = (string) ($post['login_id'] ?? '');
        $token = $this->auth->issueToken($targetId, $loginId, 'RESET', $actorId, 900, $ip);
        $banner = '<div class="alert alert-ok"><strong>One-Time 15-Minute Password Reset Code:</strong>'
            . '<div class="code-box" id="reset-code">' . LayoutView::e($token) . '</div>'
            . '<button type="button" class="btn btn-secondary btn-sm" data-copy-target="reset-code">Copy Code</button></div>';
        return ['status' => 200, 'html' => $this->showRoster($session, $banner)];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleDeactivate(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN', 'CHAIRPERSON');
        HttpGuard::requireFreshStepUp($session, 300);

        $actorId = HttpGuard::authenticatedOfficerId($session);
        $targetId = (int) ($post['officer_id'] ?? 0);
        if ($targetId === $actorId) {
            throw new RuntimeException('Cannot deactivate your own active account.', 422);
        }
        $this->auth->deactivateOfficer($targetId, $actorId, $ip);
        return ['status' => 200, 'html' => $this->showRoster($session, '<div class="alert alert-ok">Officer deactivated and all sessions revoked.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleRoles(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN', 'CHAIRPERSON');
        HttpGuard::requireFreshStepUp($session, 300);

        $targetId = (int) ($post['officer_id'] ?? 0);
        $rawRoles = (string) ($post['roles_csv'] ?? '');
        $roles = array_values(array_filter(array_map('trim', explode(',', $rawRoles)), static fn (string $v): bool => $v !== ''));
        $scope = isset($post['institute_scope']) && trim((string) $post['institute_scope']) !== '' ? trim((string) $post['institute_scope']) : null;
        $validUntil = isset($post['valid_until']) && trim((string) $post['valid_until']) !== '' ? trim((string) $post['valid_until']) : null;
        $this->roster->replaceOfficerRoles($targetId, $roles, $scope, $validUntil);
        return ['status' => 200, 'html' => $this->showRoster($session, '<div class="alert alert-ok">Officer roles updated.</div>')];
    }
}
