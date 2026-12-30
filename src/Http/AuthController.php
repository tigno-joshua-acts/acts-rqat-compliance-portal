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

    public function showLogin(string $error = '', string $notice = ''): string
    {
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $okHtml = $notice !== '' ? '<div class="alert alert-ok">' . LayoutView::e($notice) . '</div>' : '';
        $html = '<div class="card auth-box"><h1>Portal Sign In</h1>'
            . '<p class="muted">Standalone zero-email authentication with mandatory authenticator TOTP.</p>'
            . $errHtml . $okHtml
            . '<form method="post" action="/login">'
            . '<label for="login_id">Login Identifier (Assigned Personal Email or Username)</label>'
            . '<input id="login_id" name="login_id" type="text" required autocomplete="username">'
            . '<label for="password">Password</label>'
            . '<input id="password" name="password" type="password" required autocomplete="current-password">'
            . '<label for="totp_code">6-Digit Authenticator Code</label>'
            . '<input id="totp_code" name="totp_code" type="text" inputmode="numeric" pattern="[0-9]{6}" maxlength="6" placeholder="000000" required autocomplete="one-time-code">'
            . '<button class="btn" type="submit">Sign In</button> '
            . '<a href="/recover" class="link-primary">Recover password</a>'
            . '</form></div>';
        return LayoutView::render('Sign In', $html, null);
    }

    public function handleLogin(array $post, string $ip, string $ua, bool $isHttps): array
    {
        $loginId = (string) ($post['login_id'] ?? '');
        $password = (string) ($post['password'] ?? '');
        $totpCode = (string) ($post['totp_code'] ?? '');
        try {
            $user = $this->auth->login($loginId, $password, $totpCode, $ip);
            $sess = $this->sessions->create($user['officer_id'], $ip, $ua);
            setcookie(SessionManager::COOKIE_NAME, $sess['plain_token'], SessionManager::cookieOptions($isHttps));
            return ['redirect' => '/', 'status' => 303];
        } catch (Throwable $e) {
            $status = in_array((int) $e->getCode(), [401, 429], true) ? (int) $e->getCode() : 401;
            return ['html' => $this->showLogin($e->getMessage()), 'status' => $status];
        }
    }

    public function showActivate(string $token, string $error = ''): array
    {
        try {
            $enroll = $this->auth->beginActivationEnrollment($token);
        } catch (Throwable $e) {
            return [
                'status' => 400,
                'html' => LayoutView::render('Activation Error', '<div class="card auth-box"><div class="alert alert-err">' . LayoutView::e($e->getMessage()) . '</div><a href="/login">Back to Sign In</a></div>'),
            ];
        }
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="card auth-box"><h1>Activate Account &amp; Enroll TOTP</h1>'
            . '<p>Officer: <strong>' . LayoutView::e($enroll['full_name']) . '</strong><br>'
            . 'Login ID: <code>' . LayoutView::e($enroll['login_id']) . '</code></p>'
            . $errHtml
            . '<p>1. Scan this QR code in your authenticator app (or enter the Base32 secret manually):</p>'
            . '<div class="qr-wrap">' . $enroll['svg_qr'] . '</div>'
            . '<div class="code-box" id="totp-secret">' . LayoutView::e($enroll['base32_secret']) . '</div>'
            . '<p><button type="button" class="btn btn-secondary btn-sm" data-copy-target="totp-secret">Copy Secret</button></p>'
            . '<form method="post" action="/activate">'
            . '<input type="hidden" name="token" value="' . LayoutView::e($token) . '">'
            . '<label for="password">New Password (minimum 12 characters)</label>'
            . '<input id="password" name="password" type="password" minlength="12" required>'
            . '<label for="totp_code">2. Enter 6-Digit Code from Authenticator App</label>'
            . '<input id="totp_code" name="totp_code" type="text" inputmode="numeric" pattern="[0-9]{6}" required>'
            . '<button class="btn" type="submit">Complete Activation</button>'
            . '</form></div>';
        return ['status' => 200, 'html' => LayoutView::render('Activate Account', $html)];
    }

    public function handleActivate(array $post, string $ip): array
    {
        $token = (string) ($post['token'] ?? '');
        $password = (string) ($post['password'] ?? '');
        $totpCode = (string) ($post['totp_code'] ?? '');
        try {
            $res = $this->auth->completeActivation($token, $password, $totpCode, $ip);
            $codesText = implode("\n", $res['recovery_codes']);
            $html = '<div class="card auth-box"><h1>Account Activated</h1>'
                . '<div class="alert alert-ok">Your account and TOTP authenticator are now active.</div>'
                . '<p><strong>Save these 8 single-use recovery backup codes now.</strong> They will not be shown again:</p>'
                . '<pre class="code-box" id="recovery-codes">' . LayoutView::e($codesText) . '</pre>'
                . '<p><button type="button" class="btn btn-secondary btn-sm" data-copy-target="recovery-codes">Copy Recovery Codes</button> '
                . '<a class="btn" href="/login">Proceed to Sign In</a></p></div>';
            return ['status' => 200, 'html' => LayoutView::render('Activation Complete', $html)];
        } catch (Throwable $e) {
            return $this->showActivate($token, $e->getMessage());
        }
    }

    public function showRecover(string $token = '', string $error = ''): string
    {
        $errHtml = $error !== '' ? '<div class="alert alert-err">' . LayoutView::e($error) . '</div>' : '';
        $html = '<div class="card auth-box"><h1>Zero-Email Password Recovery</h1>' . $errHtml
            . '<div class="grid-2">'
            . '<form method="post" action="/recover">'
            . '<h3>Self-Service (TOTP + Recovery Code)</h3>'
            . '<input type="hidden" name="mode" value="self">'
            . '<label for="login_id">Login ID</label><input id="login_id" name="login_id" type="text" required>'
            . '<label for="totp_code">Current 6-Digit TOTP</label><input id="totp_code" name="totp_code" type="text" pattern="[0-9]{6}" required>'
            . '<label for="recovery_code">Single-Use Recovery Code</label><input id="recovery_code" name="recovery_code" type="text" required>'
            . '<label for="new_password_self">New Password (min 12 chars)</label><input id="new_password_self" name="new_password" type="password" minlength="12" required>'
            . '<button class="btn" type="submit">Reset Password</button></form>'
            . '<form method="post" action="/recover">'
            . '<h3>Admin-Issued Reset Code</h3>'
            . '<input type="hidden" name="mode" value="token">'
            . '<label for="reset_token">One-Time Reset Code</label><input id="reset_token" name="reset_token" type="text" value="' . LayoutView::e($token) . '" required>'
            . '<label for="new_password_tok">New Password (min 12 chars)</label><input id="new_password_tok" name="new_password" type="password" minlength="12" required>'
            . '<button class="btn btn-secondary" type="submit">Apply Reset Code</button></form>'
            . '</div><p><a href="/login">Back to Sign In</a></p></div>';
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
        $html = '<div class="card auth-box"><h1>TOTP Step-Up Verification</h1>'
            . '<p class="muted">Required for high-impact governance and account administration actions (valid for 5 minutes).</p>'
            . $errHtml
            . '<form method="post" action="/step-up">'
            . '<input type="hidden" name="_csrf" value="' . LayoutView::e((string) $session['csrf_token']) . '">'
            . '<label for="totp_code">6-Digit Authenticator Code</label>'
            . '<input id="totp_code" name="totp_code" type="text" inputmode="numeric" pattern="[0-9]{6}" required>'
            . '<button class="btn" type="submit">Verify Step-Up</button>'
            . '</form></div>';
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
