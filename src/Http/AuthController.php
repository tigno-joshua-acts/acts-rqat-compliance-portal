<?php
declare(strict_types=1);

namespace App\Http;

use App\Security\AuthService;
use App\Security\HttpGuard;
use App\Security\SessionManager;
use App\Security\TotpService;
use PDO;
use Throwable;

final class AuthController
{
    public function __construct(
        private readonly PDO $pdo,
        private readonly AuthService $auth,
        private readonly SessionManager $sessions,
        private readonly TotpService $totp,
        private readonly \App\Security\CryptoService $crypto
    ) {
    }

    public function showLogin(string $error = '', string $notice = '', string $next = '/'): string
    {
        $csrf = bin2hex(random_bytes(16));
        if (!headers_sent()) {
            setcookie('rqat_login_csrf', $csrf, ['expires' => time() + 900, 'path' => '/', 'httponly' => true, 'samesite' => 'Lax']);
        }
        $safeNext = preg_match('#^/(?:$|[^/])#', $next) === 1 ? $next : '/';
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $okHtml = $notice !== '' ? '<div class="alert alert-ok">' . LayoutView::e($notice) . '</div>' : '';
        $html = '<div class="auth-single"><section class="auth-card" aria-label="Sign In">'
            . '<div class="auth-brand">'
            . '<img class="auth-seal" src="/assets/acts-seal.png" alt="ACTS Colleges Official Seal">'
            . '<div><span class="badge-acts badge-info auth-badge">Step 1 &bull; Email &amp; Password</span>'
            . '<h1 class="auth-title">Sign In to RQAT Portal</h1>'
            . '<p class="auth-sub">Enter your institutional ACTS Colleges email/username and password to access your compliance tracker.</p>'
            . '</div></div>'
            . $errHtml . $okHtml
            . '<form class="auth-form" method="post" action="/login">'
            . '<input type="hidden" name="_login_csrf" value="' . LayoutView::e($csrf) . '">'
            . '<input type="hidden" name="next" value="' . LayoutView::e($safeNext) . '">'
            . '<div class="auth-field"><label for="login_id">Institutional Email or Username</label>'
            . '<input id="login_id" name="login_id" type="text" required autocomplete="username"></div>'
            . '<div class="auth-field"><label for="password">Password</label>'
            . '<div class="auth-pw-wrap"><input id="password" name="password" type="password" required autocomplete="current-password">'
            . '<button type="button" class="auth-pw-toggle" data-toggle-pw="password" aria-label="Show password" aria-pressed="false">Show</button></div></div>'
            . '<div class="auth-meta-row">'
            . '<span class="auth-meta-note">Role-based access &bull; Audit logged</span>'
            . '<a href="/recover">Recover password</a></div>'
            . '<button class="btn-acts btn-acts-primary auth-submit-btn" type="submit">Sign In to Workspace</button>'
            . '</form></section></div>';
        return LayoutView::render('Sign In', $html, null);
    }

    public function handleLogin(array $post, string $ip, string $ua, bool $isHttps): array
    {
        $loginId = (string) ($post['login_id'] ?? '');
        $password = (string) ($post['password'] ?? '');
        $totpCode = trim((string) ($post['totp_code'] ?? ''));
        $next = (string) ($post['next'] ?? '/');
        $safeNext = preg_match('#^/(?:$|[^/])#', $next) === 1 ? $next : '/';

        // Pre-auth double-submit CSRF check when _login_csrf cookie is present
        $cookieCsrf = (string) ($_COOKIE['rqat_login_csrf'] ?? '');
        $postCsrf = (string) ($post['_login_csrf'] ?? '');
        if ($cookieCsrf !== '' && !hash_equals($cookieCsrf, $postCsrf)) {
            return ['html' => $this->showLogin('Invalid login form token. Please try again.', '', $safeNext), 'status' => 403];
        }

        try {
            if ($totpCode !== '') {
                $user = $this->auth->login($loginId, $password, $totpCode, $ip);
                $sess = $this->sessions->create($user['officer_id'], $ip, $ua, null, 'VERIFIED');
                setcookie(SessionManager::COOKIE_NAME, $sess['plain_token'], SessionManager::cookieOptions($isHttps));
                return ['redirect' => $safeNext, 'status' => 303];
            }
            $user = $this->auth->loginPasswordOnly($loginId, $password, $ip);
            $sess = $this->sessions->create($user['officer_id'], $ip, $ua, null, $user['totp_state']);
            setcookie(SessionManager::COOKIE_NAME, $sess['plain_token'], SessionManager::cookieOptions($isHttps));
            $target = $user['totp_state'] === 'PENDING_VERIFY' ? '/verify-totp' : '/setup-totp';
            return ['redirect' => $target, 'status' => 303];
        } catch (Throwable $e) {
            $status = in_array((int) $e->getCode(), [401, 429], true) ? (int) $e->getCode() : 401;
            return ['html' => $this->showLogin($e->getMessage(), '', $safeNext), 'status' => $status];
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showVerifyTotp(array $session, string $error = ''): string
    {
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="auth-single"><section class="auth-card is-totp" aria-label="Verify 2FA">'
            . '<div class="auth-brand">'
            . '<img class="auth-seal" src="/assets/acts-seal.png" alt="ACTS Colleges Official Seal">'
            . '<div><span class="badge-acts badge-info">Step 2 &bull; Authenticator Verification</span>'
            . '<h1 class="auth-title mt-xs">Enter Authenticator Code</h1>'
            . '<p class="auth-sub">Enter your 6-digit TOTP code (or an 8-character recovery code) to continue.</p>'
            . '</div></div>'
            . $errHtml
            . '<form class="auth-form" method="post" action="/verify-totp">'
            . '<input type="hidden" name="_csrf" value="' . LayoutView::e((string) $session['csrf_token']) . '">'
            . '<div class="auth-field"><label for="totp_code">6-Digit TOTP or Recovery Code</label>'
            . '<input id="totp_code" name="totp_code" type="text" required autocomplete="one-time-code"></div>'
            . '<button class="btn-acts btn-acts-primary auth-submit-btn" type="submit">Verify &amp; Continue</button>'
            . '</form></section></div>';
        return LayoutView::render('Verify 2FA', $html, null);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function handleVerifyTotp(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        try {
            $this->auth->verifySessionTotpOrRecovery((int) $session['officer_id'], (string) ($post['totp_code'] ?? ''), $ip);
            $this->sessions->updateTotpState((int) $session['session_id'], 'VERIFIED', true);
            return ['status' => 303, 'redirect' => '/'];
        } catch (Throwable $e) {
            return ['status' => (int) $e->getCode() === 429 ? 429 : 401, 'html' => $this->showVerifyTotp($session, $e->getMessage())];
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showSetupTotp(array $session, string $error = ''): string
    {
        $enroll = $this->auth->beginOfficerTotpEnrollment((int) $session['officer_id']);
        $totpRequired = $this->auth->isTotpRequiredForRoles($session['roles'] ?? []);
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $skipForm = !$totpRequired
            ? '<form method="post" action="/setup-totp" class="inline-form">'
            . '<input type="hidden" name="_csrf" value="' . LayoutView::e((string) $session['csrf_token']) . '">'
            . '<input type="hidden" name="action" value="skip">'
            . '<button type="submit" class="btn-acts btn-acts-outline">Skip for now (TOTP Optional)</button></form>'
            : '<p class="muted-sm">2FA TOTP enrollment is required for your role under the current portal security policy.</p>';
        $html = '<div class="auth-single"><section class="auth-card is-totp" aria-label="Guided TOTP 2FA Setup">'
            . '<div><span class="badge-acts badge-info">Step 2 &bull; /setup-totp</span>'
            . '<h1 class="auth-title mt-xs">Guided TOTP Authenticator Setup</h1>'
            . '<p class="auth-sub">Scan this QR code with Google Authenticator or Microsoft Authenticator, then enter the 6-digit code.</p></div>'
            . $errHtml
            . '<div class="qr-box"><div class="auth-qr-wrap">' . $enroll['svg_qr'] . '</div>'
            . '<div class="auth-qr-meta">'
            . '<strong>Manual Setup Key:</strong>'
            . '<span class="mono-code" id="totp-secret">' . LayoutView::e($enroll['base32_secret']) . '</span>'
            . '</div></div>'
            . '<form class="auth-form" method="post" action="/setup-totp">'
            . '<input type="hidden" name="_csrf" value="' . LayoutView::e((string) $session['csrf_token']) . '">'
            . '<div class="auth-field"><label for="totp_code">6-Digit Authenticator Code</label>'
            . '<input id="totp_code" name="totp_code" type="text" inputmode="numeric" pattern="[0-9]{6}" required></div>'
            . '<div class="totp-actions"><button class="btn-acts btn-acts-primary" type="submit">Verify &amp; Enable 2FA</button></div>'
            . '</form>' . $skipForm . '</section></div>';
        return LayoutView::render('Set Up 2FA', $html, null);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function handleSetupTotp(array $session, array $post, string $ip): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        $totpRequired = $this->auth->isTotpRequiredForRoles($session['roles'] ?? []);
        if (($post['action'] ?? '') === 'skip' && !$totpRequired) {
            $this->sessions->updateTotpState((int) $session['session_id'], 'SKIPPED_PIC', false);
            return ['status' => 303, 'redirect' => '/'];
        }
        try {
            $this->auth->completeOfficerTotpEnrollment((int) $session['officer_id'], (string) ($post['totp_code'] ?? ''), $ip);
            $this->sessions->updateTotpState((int) $session['session_id'], 'VERIFIED', true);
            return ['status' => 303, 'redirect' => '/'];
        } catch (Throwable $e) {
            return ['status' => 422, 'html' => $this->showSetupTotp($session, $e->getMessage())];
        }
    }

    public function showActivate(string $token, string $error = ''): array
    {
        try {
            $enroll = $this->auth->beginActivationEnrollment($token);
        } catch (Throwable $e) {
            return [
                'status' => 400,
                'html' => LayoutView::render('Activation Error', '<div class="auth-single"><div class="auth-card"><div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div><a class="btn-acts btn-acts-outline" href="/login">Back to Sign In</a></div></div>'),
            ];
        }
        $totpRequired = $this->auth->isTotpRequiredForOfficer((int) $enroll['officer_id']);
        $totpBadge = $totpRequired ? 'Account Activation &amp; Required 2FA' : 'Account Activation (2FA Optional)';
        $totpLabel = $totpRequired
            ? '2. Enter 6-Digit Code from Authenticator App'
            : '2. Optional: Enter 6-Digit Authenticator Code (or leave blank to skip 2FA)';
        $totpReqAttr = $totpRequired ? ' required' : '';
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="auth-single"><div class="auth-card is-totp">'
            . '<div class="auth-brand-head">'
            . '<img src="/assets/acts-seal.png" alt="ACTS Colleges Official Seal" class="auth-seal">'
            . '<span class="badge-acts badge-info">' . $totpBadge . '</span>'
            . '</div>'
            . '<h1 class="auth-title">' . ($totpRequired ? 'Activate Account &amp; Enroll TOTP' : 'Activate Your Account') . '</h1>'
            . '<p class="auth-sub">Officer: <strong>' . LayoutView::e($enroll['full_name']) . '</strong> &bull; Login ID: <code>' . LayoutView::e($enroll['login_id']) . '</code></p>'
            . $errHtml
            . '<p class="muted-sm">' . ($totpRequired ? '1. Scan this QR code in your authenticator app (or copy the Base32 secret manually):' : '1. Optional 2FA: scan this QR code in your authenticator app if you want to enable 2FA now:') . '</p>'
            . '<div class="qr-wrap">' . $enroll['svg_qr'] . '</div>'
            . '<div class="code-box" id="totp-secret">' . LayoutView::e($enroll['base32_secret']) . '</div>'
            . '<div class="auth-meta-row"><button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-copy-target="totp-secret">Copy Secret</button></div>'
            . '<form method="post" action="/activate" class="auth-form">'
            . '<input type="hidden" name="token" value="' . LayoutView::e($token) . '">'
            . '<div class="auth-field"><label for="password">New Password (minimum 12 characters)</label>'
            . '<input id="password" name="password" type="password" class="form-control" minlength="12" required></div>'
            . '<div class="auth-field"><label for="totp_code">' . $totpLabel . '</label>'
            . '<input id="totp_code" name="totp_code" type="text" class="form-control" inputmode="numeric" pattern="[0-9]{6}" placeholder="000000"' . $totpReqAttr . '></div>'
            . '<button class="btn-acts btn-acts-primary auth-submit-btn" type="submit">Complete Activation</button>'
            . '</form></div></div>';
        return ['status' => 200, 'html' => LayoutView::render('Activate Account', $html)];
    }

    public function handleActivate(array $post, string $ip): array
    {
        $token = (string) ($post['token'] ?? '');
        $password = (string) ($post['password'] ?? '');
        $totpCode = (string) ($post['totp_code'] ?? '');
        try {
            $res = $this->auth->completeActivation($token, $password, $totpCode, $ip);
            if ($res['recovery_codes'] === []) {
                $html = '<div class="auth-single"><div class="auth-card">'
                    . '<h1 class="auth-title">Account Activated</h1>'
                    . '<div class="alert alert-ok">Your account is now active. Two-factor authentication (TOTP) was skipped and remains optional for your role.</div>'
                    . '<div class="totp-actions"><a class="btn-acts btn-acts-primary" href="/login">Proceed to Sign In</a></div>'
                    . '</div></div>';
                return ['status' => 200, 'html' => LayoutView::render('Activation Complete', $html)];
            }
            $codesText = implode("\n", $res['recovery_codes']);
            $html = '<div class="auth-single"><div class="auth-card">'
                . '<h1 class="auth-title">Account Activated</h1>'
                . '<div class="alert alert-ok">Your account and TOTP authenticator are now active.</div>'
                . '<p class="auth-sub"><strong>Save these 8 single-use recovery backup codes now.</strong> They will not be shown again:</p>'
                . '<pre class="code-box" id="recovery-codes">' . LayoutView::e($codesText) . '</pre>'
                . '<div class="totp-actions">'
                . '<button type="button" class="btn-acts btn-acts-outline btn-acts-sm" data-copy-target="recovery-codes">Copy Recovery Codes</button>'
                . '<a class="btn-acts btn-acts-primary" href="/login">Proceed to Sign In</a>'
                . '</div></div></div>';
            return ['status' => 200, 'html' => LayoutView::render('Activation Complete', $html)];
        } catch (Throwable $e) {
            return $this->showActivate($token, $e->getMessage());
        }
    }

    public function showRecover(string $token = '', string $error = ''): string
    {
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="auth-single"><div class="auth-card is-wide">'
            . '<div class="auth-brand-head">'
            . '<img src="/assets/acts-seal.png" alt="ACTS Colleges Official Seal" class="auth-seal">'
            . '<span class="badge-acts badge-info">Account Recovery</span>'
            . '</div>'
            . '<h1 class="auth-title">Zero-Email Password Recovery</h1>'
            . $errHtml
            . '<div class="grid-2">'
            . '<form method="post" action="/recover" class="auth-form">'
            . '<h3>Self-Service (TOTP + Recovery Code)</h3>'
            . '<input type="hidden" name="mode" value="self">'
            . '<div class="auth-field"><label for="login_id">Login ID</label><input id="login_id" name="login_id" type="text" class="form-control" required></div>'
            . '<div class="auth-field"><label for="totp_code">Current 6-Digit TOTP</label><input id="totp_code" name="totp_code" type="text" class="form-control" pattern="[0-9]{6}" required></div>'
            . '<div class="auth-field"><label for="recovery_code">Single-Use Recovery Code</label><input id="recovery_code" name="recovery_code" type="text" class="form-control" required></div>'
            . '<div class="auth-field"><label for="new_password_self">New Password (min 12 chars)</label><input id="new_password_self" name="new_password" type="password" class="form-control" minlength="12" required></div>'
            . '<button class="btn-acts btn-acts-primary auth-submit-btn" type="submit">Reset Password</button></form>'
            . '<form method="post" action="/recover" class="auth-form">'
            . '<h3>Admin-Issued Reset Code</h3>'
            . '<input type="hidden" name="mode" value="token">'
            . '<div class="auth-field"><label for="reset_token">One-Time Reset Code</label><input id="reset_token" name="reset_token" type="text" class="form-control" value="' . LayoutView::e($token) . '" required></div>'
            . '<div class="auth-field"><label for="new_password_tok">New Password (min 12 chars)</label><input id="new_password_tok" name="new_password" type="password" class="form-control" minlength="12" required></div>'
            . '<button class="btn-acts btn-acts-outline auth-submit-btn" type="submit">Apply Reset Code</button></form>'
            . '</div><div class="auth-meta-row"><a href="/login">Back to Sign In</a></div></div></div>';
        return LayoutView::render('Password Recovery', $html);
    }

    public function handleRecover(array $post, string $ip): array
    {
        $mode = (string) ($post['mode'] ?? 'self');
        $newPassword = (string) ($post['new_password'] ?? '');
        try {
            if ($mode === 'token') {
                $this->auth->resetPasswordWithToken((string) ($post['reset_token'] ?? ''), $newPassword, $ip);
            } else {
                $this->auth->resetPasswordSelfService(
                    (string) ($post['login_id'] ?? ''),
                    (string) ($post['totp_code'] ?? ''),
                    (string) ($post['recovery_code'] ?? ''),
                    $newPassword,
                    $ip
                );
            }
            return ['status' => 200, 'html' => $this->showLogin('', 'Password updated. All previous sessions were revoked.')];
        } catch (Throwable $e) {
            $status = (int) $e->getCode() === 429 ? 429 : 400;
            return ['status' => $status, 'html' => $this->showRecover((string) ($post['reset_token'] ?? ''), $e->getMessage())];
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public function showStepUp(array $session, string $error = ''): string
    {
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="auth-single"><div class="auth-card is-totp">'
            . '<div class="auth-brand-head">'
            . '<img src="/assets/acts-seal.png" alt="ACTS Colleges Official Seal" class="auth-seal">'
            . '<span class="badge-acts badge-info">Step-Up Security</span>'
            . '</div>'
            . '<h1 class="auth-title">TOTP Step-Up Verification</h1>'
            . '<p class="auth-sub">Required for high-impact governance and account administration actions (valid for 5 minutes).</p>'
            . $errHtml
            . '<form method="post" action="/step-up" class="auth-form">'
            . '<input type="hidden" name="_csrf" value="' . LayoutView::e((string) $session['csrf_token']) . '">'
            . '<div class="auth-field"><label for="totp_code">6-Digit Authenticator Code</label>'
            . '<input id="totp_code" name="totp_code" type="text" class="form-control" inputmode="numeric" pattern="[0-9]{6}" placeholder="000000" required></div>'
            . '<button class="btn-acts btn-acts-primary auth-submit-btn" type="submit">Verify Step-Up</button>'
            . '</form></div></div>';
        return LayoutView::render('Step-Up Verification', $html, $session);
    }

    /**
     * @param array<string, mixed> $session
     */
    public function handleStepUp(array $session, array $post): array
    {
        HttpGuard::requireCsrf($session, isset($post['_csrf']) ? (string) $post['_csrf'] : null);
        $oid = HttpGuard::authenticatedOfficerId($session);
        $code = (string) ($post['totp_code'] ?? '');
        if ($this->totp->verifyAndConsume($this->pdo, $this->crypto, $oid, $code)) {
            $this->sessions->markStepUpVerified((int) $session['session_id']);
            return ['status' => 303, 'redirect' => '/roster'];
        }
        return ['status' => 422, 'html' => $this->showStepUp($session, 'Invalid or reused authenticator code.')];
    }
}
