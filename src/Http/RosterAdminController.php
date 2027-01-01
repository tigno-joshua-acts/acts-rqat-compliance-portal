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

        $canAdmin = \App\Security\Rbac::isSteeringCommittee($session['roles'] ?? []);
        $isSuperAdmin = \App\Security\Rbac::isSuperAdmin($session['roles'] ?? []);

        $instHtml = '';
        foreach ($institutes as $inst) {
            $instHtml .= '<span class="badge-acts badge-neutral">' . LayoutView::e((string) $inst['code']) . ' &mdash; ' . LayoutView::e((string) $inst['name']) . '</span> ';
        }

        $rowsHtml = '';
        $cntActive = 0;
        $cntPending = 0;
        $cntDeactivated = 0;
        foreach ($officers as $off) {
            $oid = (int) $off['officer_id'];
            $uniqueRoles = array_values(array_unique(array_filter(array_map('strval', $off['roles']))));
            $rolesStr = implode(', ', $uniqueRoles);
            $rolePillsHtml = '<div class="roster-role-pills">';
            foreach ($uniqueRoles as $rName) {
                $rCls = str_contains($rName, 'CHAIR') || str_contains($rName, 'PRESIDENT') || str_contains($rName, 'ADMIN')
                    ? 'badge-info'
                    : (str_contains($rName, 'VP') || str_contains($rName, 'DEAN') ? 'badge-warn' : 'badge-neutral');
                $rolePillsHtml .= '<span class="badge-acts ' . $rCls . '">' . LayoutView::e($rName) . '</span>';
            }
            $rolePillsHtml .= '</div>';
            $conflictsStr = $off['dual_hat_conflict_keys'] !== [] ? implode(', ', $off['dual_hat_conflict_keys']) : 'None';
            $statusTxt = $off['is_active'] ? ($off['credential_enabled'] ? 'Active' : 'Pending') : 'Deactivated';
            if (!$off['is_active']) {
                $cntDeactivated++;
            } elseif ($off['credential_enabled']) {
                $cntActive++;
            } else {
                $cntPending++;
            }
            $statusBadge = $off['is_active']
                ? ($off['credential_enabled'] ? '<span class="badge-acts badge-ok">Active</span>' : '<span class="badge-acts badge-warn">Pending Activation</span>')
                : '<span class="badge-acts badge-err">Deactivated</span>';

            $defaultLogin = (string) ($off['login_id'] ?? '');
            $formalName = (string) ($off['formal_name'] ?? $off['full_name']);
            $commDesig = trim((string) ($off['committee_designation'] ?? ''));
            $actionsHtml = '';
            if ($canAdmin && $off['is_active']) {
                $editPayload = LayoutView::e(json_encode([
                    'officer_id' => $oid,
                    'first_name' => (string) ($off['first_name'] ?? ''),
                    'middle_name' => (string) ($off['middle_name'] ?? ''),
                    'last_name' => (string) ($off['last_name'] ?? ''),
                    'honorific' => (string) ($off['honorific'] ?? ''),
                    'credentials' => (string) ($off['credentials'] ?? ''),
                    'institutional_title' => (string) $off['institutional_title'],
                    'committee_designation' => $commDesig,
                ], JSON_THROW_ON_ERROR));
                $invitePayload = LayoutView::e(json_encode([
                    'officer_id' => $oid,
                    'full_name' => $formalName,
                    'title' => (string) $off['institutional_title'],
                    'institute' => (string) ($off['institute_code'] ?? 'Institutional'),
                    'roles' => $rolesStr !== '' ? $rolesStr : 'PIC',
                    'status' => $statusTxt === 'Pending' ? 'Pending Activation' : $statusTxt,
                    'login_id' => $defaultLogin,
                ], JSON_THROW_ON_ERROR));
                $inviteBtnLabel = $off['credential_enabled'] ? 'Re-Issue Invite' : 'Issue Invite';
                $menuId = 'roster-more-' . $oid;
                $moreItems = '<button type="button" class="popover-item-btn" data-roster-edit="' . $editPayload . '">Edit Profile</button>';
                if ($off['credential_enabled']) {
                    $moreItems .= '<form method="post" action="/roster/reset-code">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<input type="hidden" name="login_id" value="' . LayoutView::e($defaultLogin) . '">'
                        . '<button type="submit" class="popover-item-btn">15m Reset Code</button></form>';
                }
                if ($oid !== (int) $session['officer_id']) {
                    $moreItems .= '<div class="popover-divider"></div>'
                        . '<form method="post" action="/roster/deactivate">'
                        . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                        . '<input type="hidden" name="officer_id" value="' . $oid . '">'
                        . '<button type="submit" class="popover-item-btn is-danger">Deactivate Officer</button></form>';
                }
                $actionsHtml = '<div class="action-btn-group">'
                    . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-roster-invite="' . $invitePayload . '">' . $inviteBtnLabel . '</button>'
                    . '<div class="popover-anchor">'
                    . '<button type="button" class="row-more-btn" data-popover-btn="' . $menuId . '" aria-expanded="false" aria-haspopup="true" aria-label="More officer actions">&hellip;</button>'
                    . '<div id="' . $menuId . '" class="popover-menu is-narrow" hidden>' . $moreItems . '</div>'
                    . '</div></div>';
            }

            $loginSub = $defaultLogin !== ''
                ? '<div class="muted-sm mt-xs">Login: <span class="mono-code">' . LayoutView::e($defaultLogin) . '</span></div>'
                : '<div class="muted-sm mt-xs">No activation login assigned yet</div>';

            $displaySub = $commDesig !== '' ? (string) $off['institutional_title'] . ' • ' . $commDesig : (string) $off['institutional_title'];
            $rowsHtml .= '<tr data-roster-row="1" data-role="' . LayoutView::e(strtolower($rolesStr)) . '" data-status="' . LayoutView::e(strtolower($statusTxt)) . '">'
                . '<td>' . LayoutView::personChip($formalName, $displaySub) . $loginSub . '</td>'
                . '<td><span class="badge-acts badge-info">' . LayoutView::e((string) ($off['institute_code'] ?? 'Institutional')) . '</span></td>'
                . '<td>' . $rolePillsHtml . '</td>'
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

        $addUserBtn = $canAdmin
            ? '<button type="button" class="btn-acts btn-acts-primary btn-acts-sm" data-open-modal="modal-roster-add">+ Add User</button>'
            : '';

        $helpPopover = '<div class="popover-anchor">'
            . '<button type="button" id="roster-help-btn" class="btn-acts btn-acts-outline btn-acts-sm" data-popover-btn="roster-help-popover" aria-expanded="false">? Help</button>'
            . '<div id="roster-help-popover" class="popover-menu is-help" hidden>'
            . '<div class="popover-head"><span>Officer Roster Guide</span></div>'
            . '<p class="muted-sm">1. Click Issue Invite on an officer &bull; 2. Enter or confirm email/login ID &bull; 3. Share the 48-hour single-use activation link.</p>'
            . '</div></div>';

        $pageHeader = '<div class="page-header">'
            . '<div><h1>Officer Roster</h1>'
            . '<p class="page-subtitle">Manage committee roles, Active/Pending access, dual-hat protections, and zero-email activation invites.</p></div>'
            . '<div class="header-actions">'
            . '<span class="badge-acts badge-ok">' . $cntActive . ' Active</span>'
            . '<span class="badge-acts badge-warn">' . $cntPending . ' Pending</span>'
            . ($cntDeactivated > 0 ? '<span class="badge-acts badge-err">' . $cntDeactivated . ' Deactivated</span>' : '')
            . '<span class="badge-acts badge-info">' . count($officers) . ' Total</span>'
            . $helpPopover
            . $addUserBtn
            . '</div></div>';

        $rosterToolbar = '<div class="roster-toolbar">'
            . '<div class="roster-filters">'
            . '<div class="roster-field"><label for="rf-status">Status</label><select id="rf-status"><option value="">All</option><option value="active">Active</option><option value="pending">Pending Activation</option><option value="deactivated">Deactivated</option></select></div>'
            . '<div class="roster-field"><label for="rf-search">Search Officer</label><input id="rf-search" type="search" placeholder="Name, title, or dual-hat key..."></div>'
            . '<span id="rf-live-count" class="muted-sm" aria-live="polite"></span>'
            . '</div>'
            . '<div>' . $instHtml . '</div></div>';

        $totpPolicyCard = '';
        if ($isSuperAdmin) {
            $curMode = $this->auth->getTotpEnforcementMode();
            $modes = [
                'super_admin_only' => 'Super Admin Only (Default — Optional for All Other Accounts)',
                'steering_and_super_admin' => 'Steering Committee + Super Admin (Optional for Regular PICs)',
                'all_users' => 'All Users (Mandatory TOTP for Everyone)',
            ];
            $modeOpts = '';
            foreach ($modes as $mVal => $mLbl) {
                $sel = $mVal === $curMode ? ' selected' : '';
                $modeOpts .= '<option value="' . LayoutView::e($mVal) . '"' . $sel . '>' . LayoutView::e($mLbl) . '</option>';
            }
            $totpPolicyCard = '<details class="panel-card mb-md" aria-label="TOTP Security Policy Configuration">'
                . '<summary class="panel-header roster-policy-summary"><h2>Security Policy: TOTP 2FA Enforcement (Super Admin Only)</h2>'
                . '<span class="badge-acts badge-info">' . LayoutView::e($curMode) . '</span></summary>'
                . '<div class="panel-body">'
                . '<form method="post" action="/roster/totp-policy" class="filter-card">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<div class="filter-field"><label for="totp_enforcement_mode">TOTP Requirement Scope</label>'
                . '<select id="totp_enforcement_mode" name="totp_enforcement_mode" class="form-select form-select-sm">' . $modeOpts . '</select></div>'
                . '<div class="filter-actions"><button type="submit" class="btn-acts btn-acts-outline">Save TOTP Policy</button></div>'
                . '</form></div></details>';
        }

        $body = $bannerHtml
            . $pageHeader
            . $totpPolicyCard
            . $rosterToolbar
            . '<section class="panel-card" aria-label="Officer Roster Table">'
            . '<div class="panel-header"><h2>Committee Roster &amp; Officer Accounts</h2></div>'
            . '<div class="table-responsive-wrap"><table id="roster-table" class="data-table"><thead><tr><th scope="col">Officer</th><th scope="col">Institute</th><th scope="col">Roles</th><th scope="col">Dual-Hat Keys</th><th scope="col">Status</th><th scope="col">Account Actions (Step-Up)</th></tr></thead>'
            . '<tbody>' . $rowsHtml . '<tr id="rf-empty-row" hidden><td colspan="6" class="muted">No officers match the current filter.</td></tr></tbody></table></div></section>'
            . '<section class="panel-card" aria-label="12 Institutional PIC Deliverable Mappings">'
            . '<div class="panel-header"><h2>12 Institutional PIC Deliverable Mappings</h2></div>'
            . '<div class="table-responsive-wrap"><table class="data-table"><thead><tr><th scope="col">PIC Code</th><th scope="col">Officer</th><th scope="col">Directive Ref</th><th scope="col">Assigned Part I / Part II Deliverables</th></tr></thead>'
            . '<tbody>' . $picHtml . '</tbody></table></div></section>'
            . ($canAdmin
                ? '<div id="modal-roster-invite" class="wizard-modal-backdrop" hidden>'
                . '<div class="wizard-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modal-roster-invite-title">'
                . '<div class="wizard-modal-header"><div><h3 id="modal-roster-invite-title" class="wizard-modal-title">Issue Account Activation Invite</h3>'
                . '<div class="wizard-modal-subtitle">48-Hour Single-Use Activation Link &bull; Zero Email Sent</div></div>'
                . '<button type="button" class="wizard-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
                . '<form method="post" action="/roster/invite" data-wizard="1">'
                . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
                . '<input type="hidden" name="officer_id" id="inv-oid">'
                . '<div data-wiz-step="1"><div class="wizard-modal-body">'
                . '<div class="wizard-stepper"><span class="step-pill is-active">1. Enter Activation Details</span><span class="step-pill">2. Review &amp; Confirm</span></div>'
                . '<div class="wizard-guide-box"><strong>What you need to do:</strong> Enter or confirm the officer&rsquo;s email / login ID. The system will generate a single-use 48-hour activation link so they can set their password and 2FA/TOTP.</div>'
                . '<div id="inv-officer-banner" class="transition-banner"></div>'
                . '<label class="modal-label">Officer Email / Login ID<input type="text" inputmode="email" name="login_id" id="inv-login" class="form-control form-control-sm" placeholder="e.g., name@actscolleges.edu.ph" required></label>'
                . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button><button type="button" class="btn-acts btn-acts-primary" data-wiz-next>Review Changes &rarr;</button></div></div>'
                . '<div data-wiz-step="2" hidden><div class="wizard-modal-body">'
                . '<div class="wizard-stepper"><span class="step-pill is-done">&#10003; 1. Enter Activation Details</span><span class="step-pill is-active">2. Review &amp; Confirm</span></div>'
                . '<div class="wizard-guide-box"><strong>Confirm action:</strong> Verify the officer and login ID below before generating the 48-hour activation link.</div>'
                . '<div class="wizard-diff-list" data-wiz-summary></div>'
                . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-wiz-back>&larr; Back</button><button type="submit" class="btn-acts btn-acts-primary">Generate Activation Link</button></div></div>'
                . '</form></div></div>'
                . $this->renderAddUserModal($csrf, $institutes)
                . $this->renderEditProfileModal($csrf)
                : '');

        $cySvc = new \App\Domain\CycleService($this->roster->pdo());
        $cycleCtx = [
            'active' => $cySvc->resolveActiveCycle($session, null),
            'cycles' => $cySvc->listCycles(),
            'programs' => $cySvc->listActivePrograms(),
            'can_manage' => \App\Security\Rbac::canManageCycles($session['roles'] ?? []),
        ];

        return LayoutView::render('Officer Roster', $body, $session, $cycleCtx);
    }

    /**
     * @param list<array<string, mixed>> $institutes
     */
    private function renderAddUserModal(string $csrf, array $institutes): string
    {
        $instOpts = '<option value="">Institutional (No Specific Institute)</option>';
        foreach ($institutes as $inst) {
            $instOpts .= '<option value="' . (int) $inst['institute_id'] . '">'
                . LayoutView::e((string) $inst['code'] . ' — ' . (string) $inst['name']) . '</option>';
        }
        $roleOpts = '<option value="PIC">PIC (Person-In-Charge)</option>'
            . '<option value="CO_CHAIR_DEAN">Co-Chair / Dean (Steering Committee)</option>'
            . '<option value="SECRETARIAT">Secretariat (Steering Committee)</option>'
            . '<option value="CHAIRPERSON">Chairperson (Steering Committee)</option>'
            . '<option value="MIS_ADMIN">MIS Admin (Steering Committee)</option>'
            . '<option value="BOT_MEMBER">BOT Member (Steering Committee)</option>'
            . '<option value="PRESIDENT_BOT">President / BOT Chair (Steering Committee)</option>';

        return '<div id="modal-roster-add" class="wizard-modal-backdrop" hidden>'
            . '<div class="wizard-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modal-roster-add-title">'
            . '<div class="wizard-modal-header"><div><h3 id="modal-roster-add-title" class="wizard-modal-title">Add New User / Officer</h3>'
            . '<div class="wizard-modal-subtitle">Create Officer Account &amp; Optional 48h Activation Invite</div></div>'
            . '<button type="button" class="wizard-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
            . '<form method="post" action="/roster/create" data-wizard="1">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<div data-wiz-step="1"><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-active">1. Enter User Details</span><span class="step-pill">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box"><strong>What you need to do:</strong> Enter the new user&rsquo;s separated name, honorific/credentials, institutional title, and committee designation. If you include an Email / Login ID, the system will also generate a 48-hour activation link immediately.</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Honorific (Optional)<input type="text" name="honorific" class="form-control form-control-sm" placeholder="e.g., DR., MR., MS."></label>'
            . '<label class="modal-label">First Name<input type="text" name="first_name" class="form-control form-control-sm" placeholder="e.g., Juan" required></label>'
            . '</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Middle Name / Initial (Optional)<input type="text" name="middle_name" class="form-control form-control-sm" placeholder="e.g., D."></label>'
            . '<label class="modal-label">Last Name<input type="text" name="last_name" class="form-control form-control-sm" placeholder="e.g., Dela Cruz" required></label>'
            . '</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Credentials / Suffix (Optional)<input type="text" name="credentials" class="form-control form-control-sm" placeholder="e.g., CpE, MIT"></label>'
            . '<label class="modal-label">Institutional Title / Office<input type="text" name="institutional_title" class="form-control form-control-sm" placeholder="e.g., BSCS Faculty / Coordinator" required></label>'
            . '</div>'
            . '<label class="modal-label">Committee Designation (Optional)<input type="text" name="committee_designation" class="form-control form-control-sm" placeholder="e.g., Secretariat, RQAT Compliance Steering Committee"></label>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Institute<select name="institute_id" class="form-select form-select-sm">' . $instOpts . '</select></label>'
            . '<label class="modal-label">Primary Role<select name="role_code" class="form-select form-select-sm">' . $roleOpts . '</select></label>'
            . '</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Activation Email / Login ID (Optional)<input type="text" inputmode="email" name="login_id" class="form-control form-control-sm" placeholder="e.g., name@actscolleges.edu.ph"></label>'
            . '<label class="modal-label">Dual-Hat Conflict Keys (Optional)<input type="text" name="dual_hat_keys" class="form-control form-control-sm" placeholder="Comma-separated, e.g., HR_RECORDS"></label>'
            . '</div>'
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button><button type="button" class="btn-acts btn-acts-primary" data-wiz-next>Review Changes &rarr;</button></div></div>'
            . '<div data-wiz-step="2" hidden><div class="wizard-modal-body">'
            . '<div class="wizard-stepper"><span class="step-pill is-done">&#10003; 1. Enter User Details</span><span class="step-pill is-active">2. Review &amp; Confirm</span></div>'
            . '<div class="wizard-guide-box"><strong>Confirm action:</strong> Verify the new officer&rsquo;s details below before adding them to the roster.</div>'
            . '<div class="wizard-diff-list" data-wiz-summary></div>'
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-wiz-back>&larr; Back</button><button type="submit" class="btn-acts btn-acts-primary">Create User</button></div></div>'
            . '</form></div></div>';
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleCreateUser(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN', 'SECRETARIAT', 'CHAIRPERSON');
        HttpGuard::requireFreshStepUp($session, 300);

        $actorId = HttpGuard::authenticatedOfficerId($session);
        $firstName = trim((string) ($post['first_name'] ?? ''));
        $middleName = trim((string) ($post['middle_name'] ?? ''));
        $lastName = trim((string) ($post['last_name'] ?? ''));
        $honorific = trim((string) ($post['honorific'] ?? ''));
        $credentials = trim((string) ($post['credentials'] ?? ''));
        $fullName = trim((string) ($post['full_name'] ?? ''));
        $displayName = $fullName !== '' ? $fullName : strtoupper(trim($lastName . ', ' . $firstName));
        $title = trim((string) ($post['institutional_title'] ?? ''));
        $commDesig = trim((string) ($post['committee_designation'] ?? ''));
        $instId = isset($post['institute_id']) && (int) $post['institute_id'] > 0 ? (int) $post['institute_id'] : null;
        $roleCode = trim((string) ($post['role_code'] ?? 'PIC'));
        $rawKeys = (string) ($post['dual_hat_keys'] ?? '');
        $dualHatKeys = array_values(array_filter(array_map('trim', explode(',', $rawKeys)), static fn (string $v): bool => $v !== ''));

        $newOfficerId = $this->roster->createOfficer(
            $fullName,
            $title,
            $instId,
            [$roleCode !== '' ? $roleCode : 'PIC'],
            $dualHatKeys,
            $firstName,
            $middleName,
            $lastName,
            $honorific,
            $credentials,
            $commDesig
        );

        $loginId = trim((string) ($post['login_id'] ?? ''));
        if ($loginId !== '') {
            $token = $this->auth->issueToken($newOfficerId, $loginId, 'ACTIVATE', $actorId, 172800, $ip);
            $url = '/activate?token=' . $token;
            $banner = '<div class="alert alert-ok"><strong>User &ldquo;' . LayoutView::e($displayName) . '&rdquo; added &amp; One-Time Activation Link issued (valid 48h, zero email sent):</strong>'
                . '<div class="code-box" id="issued-code">' . LayoutView::e($url) . '</div>'
                . '<button type="button" class="btn btn-secondary btn-sm" data-copy-target="issued-code">Copy Link</button></div>';
            return ['status' => 200, 'html' => $this->showRoster($session, $banner)];
        }

        return ['status' => 200, 'html' => $this->showRoster($session, '<div class="alert alert-ok">User <strong>' . LayoutView::e($displayName) . '</strong> added to Officer Roster. Click <strong>Issue Invite</strong> to generate an activation link.</div>')];
    }

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleUpdateProfile(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        HttpGuard::requireRole($session, 'MIS_ADMIN', 'SECRETARIAT', 'CHAIRPERSON');
        HttpGuard::requireFreshStepUp($session, 300);

        $targetId = (int) ($post['officer_id'] ?? 0);
        $this->roster->updateOfficerProfile($targetId, $post);
        return ['status' => 200, 'html' => $this->showRoster($session, '<div class="alert alert-ok">Officer profile and document designations updated.</div>')];
    }

    private function renderEditProfileModal(string $csrf): string
    {
        return '<div id="modal-roster-edit" class="wizard-modal-backdrop" hidden>'
            . '<div class="wizard-modal-dialog" role="dialog" aria-modal="true" aria-labelledby="modal-roster-edit-title">'
            . '<div class="wizard-modal-header"><div><h3 id="modal-roster-edit-title" class="wizard-modal-title">Edit Officer Name &amp; Designations</h3>'
            . '<div class="wizard-modal-subtitle">Applied automatically to generated Binder Kit &amp; compliance documents</div></div>'
            . '<button type="button" class="wizard-modal-close" data-close-modal aria-label="Close">&times;</button></div>'
            . '<form method="post" action="/roster/update-profile" data-wizard="1">'
            . '<input type="hidden" name="_csrf" value="' . $csrf . '">'
            . '<input type="hidden" name="officer_id" id="ed-oid">'
            . '<div data-wiz-step="1"><div class="wizard-modal-body">'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Honorific<input type="text" name="honorific" id="ed-hon" class="form-control form-control-sm" placeholder="e.g., DR., MR., MS."></label>'
            . '<label class="modal-label">First Name<input type="text" name="first_name" id="ed-first" class="form-control form-control-sm" required></label>'
            . '</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Middle Name / Initial<input type="text" name="middle_name" id="ed-mid" class="form-control form-control-sm"></label>'
            . '<label class="modal-label">Last Name<input type="text" name="last_name" id="ed-last" class="form-control form-control-sm" required></label>'
            . '</div>'
            . '<div class="wizard-modal-grid">'
            . '<label class="modal-label">Credentials / Suffix<input type="text" name="credentials" id="ed-cred" class="form-control form-control-sm" placeholder="e.g., CpE, MIT"></label>'
            . '<label class="modal-label">Institutional Title<input type="text" name="institutional_title" id="ed-title" class="form-control form-control-sm" required></label>'
            . '</div>'
            . '<label class="modal-label">Committee Designation<input type="text" name="committee_designation" id="ed-desig" class="form-control form-control-sm" placeholder="e.g., Vice-Chair, RQAT Compliance Steering Committee"></label>'
            . '</div><div class="wizard-modal-footer"><button type="button" class="btn-acts btn-acts-outline" data-close-modal>Cancel</button><button type="submit" class="btn-acts btn-acts-primary">Save Profile</button></div></div>'
            . '</form></div></div>';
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

    /**
     * @param array<string, mixed> $session
     * @return array{status: int, html: string}
     */
    public function handleTotpPolicy(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        if (!\App\Security\Rbac::isSuperAdmin($session['roles'] ?? [])) {
            throw new RuntimeException('Only Super Admin can configure TOTP enforcement.', 403);
        }
        HttpGuard::requireFreshStepUp($session, 300);

        $actorId = HttpGuard::authenticatedOfficerId($session);
        $mode = trim((string) ($post['totp_enforcement_mode'] ?? 'super_admin_only'));
        $this->auth->setTotpEnforcementMode($mode, $actorId, $ip);
        return ['status' => 200, 'html' => $this->showRoster($session, '<div class="alert alert-ok">TOTP enforcement policy updated to <strong>' . LayoutView::e($mode) . '</strong>.</div>')];
    }
}
