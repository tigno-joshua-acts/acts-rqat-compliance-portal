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

        $canAdmin = false;
        foreach (['MIS_ADMIN', 'CHAIRPERSON', 'SECRETARIAT'] as $r) {
            if (in_array($r, $session['roles'] ?? [], true)) {
                $canAdmin = true;
                break;
            }
        }

        $instHtml = '';
        foreach ($institutes as $inst) {
            $instHtml .= '<span class="badge badge-neutral">' . LayoutView::e((string) $inst['code']) . ' — ' . LayoutView::e((string) $inst['name']) . '</span> ';
        }

        $rowsHtml = '';
        foreach ($officers as $off) {
            $oid = (int) $off['officer_id'];
            $rolesStr = implode(', ', $off['roles']);
            $conflictsStr = $off['dual_hat_conflict_keys'] !== [] ? implode(', ', $off['dual_hat_conflict_keys']) : 'None';
            $statusBadge = $off['is_active']
                ? ($off['credential_enabled'] ? '<span class="badge badge-ok">Active</span>' : '<span class="badge badge-warn">Pending Activation</span>')
                : '<span class="badge badge-err">Deactivated</span>';

            $actionsHtml = '';
            if ($canAdmin && $off['is_active']) {
                $defaultLogin = (string) ($off['login_id'] ?? '');
                $actionsHtml = '<form method="post" action="/roster/invite" class="inline-form">'
                    . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                    . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                    . '<input type="text" name="login_id" value="' . LayoutView::e($defaultLogin) . '" placeholder="personal.email@domain.com" required>'
                    . '<button type="submit" class="btn btn-sm">Issue Invite</button></form> '
                    . ($off['credential_enabled']
                        ? '<form method="post" action="/roster/reset-code" class="inline-form">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<input type="hidden" name="login_id" value="' . LayoutView::e($defaultLogin) . '">'
                        . '<button type="submit" class="btn btn-secondary btn-sm">15m Reset Code</button></form> '
                        : '')
                    . ($oid !== (int) $session['officer_id']
                        ? '<form method="post" action="/roster/deactivate" class="inline-form">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<button type="submit" class="btn btn-danger btn-sm">Deactivate</button></form>'
                        : '');
            }

            $rowsHtml .= '<tr><td><strong>' . LayoutView::e((string) $off['full_name']) . '</strong><br><span class="muted">'
                . LayoutView::e((string) $off['institutional_title']) . '</span></td>'
                . '<td>' . LayoutView::e((string) ($off['institute_code'] ?? 'Institutional')) . '</td>'
                . '<td>' . LayoutView::e($rolesStr) . '</td>'
                . '<td><code>' . LayoutView::e($conflictsStr) . '</code></td>'
                . '<td>' . $statusBadge . '</td>'
                . '<td>' . $actionsHtml . '</td></tr>';
        }

        $picHtml = '';
        foreach ($pics as $p) {
            $areas = implode('; ', $p['assigned_areas']);
            $picHtml .= '<tr><td><code>' . LayoutView::e((string) $p['pic_code']) . '</code></td>'
                . '<td>' . LayoutView::e((string) $p['full_name']) . '</td>'
                . '<td><code>' . LayoutView::e((string) $p['letter_ref']) . '</code></td>'
                . '<td>' . LayoutView::e($areas) . '</td></tr>';
        }

        $body = $bannerHtml
            . LayoutView::screenGuide(
                'Committee Roster &amp; Officer Accounts',
                'View the 12 PIC deliverable assignments, dual-hat conflict protections, and issue zero-email activation or reset codes.',
                'Next Step: School Permits',
                '/institution'
            )
            . '<div class="card"><h1>Committee Roster, Dual-Hat Matrix &amp; Accounts</h1><p>' . $instHtml . '</p>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>Officer</th><th>Institute</th><th>Roles</th><th>Dual-Hat Keys</th><th>Status</th><th>Zero-Email Admin (Step-Up)</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '</tbody></table></div></div>'
            . '<div class="card"><h2>12 Institutional PIC Deliverable Mappings</h2>'
            . '<div class="table-responsive"><table class="table table-sm table-hover align-middle"><thead><tr><th>PIC Code</th><th>Officer</th><th>Directive Ref</th><th>Assigned Part I / Part II Deliverables</th></tr></thead>'
            . '<tbody>' . $picHtml . '</tbody></table></div></div>';

        return LayoutView::render('Roster & Accounts', $body, $session);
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
