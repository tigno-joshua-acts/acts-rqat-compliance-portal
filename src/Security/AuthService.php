<?php
declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;
use PDO;
use RuntimeException;

final class AuthService
{
    private const GENERIC_LOGIN_ERROR = 'Invalid credentials or verification code.';

    public function __construct(
        private readonly PDO $pdo,
        private readonly CryptoService $crypto,
        private readonly TotpService $totp,
        private readonly RateLimiter $rateLimiter
    ) {
    }

    public function issueToken(
        int $officerId,
        string $loginId,
        string $purpose,
        ?int $issuedByOfficerId,
        int $ttlSeconds,
        string $ip
    ): string {
        if (!in_array($purpose, ['ACTIVATE', 'RESET'], true)) {
            throw new InvalidArgumentException('Invalid token purpose.');
        }
        $normalizedLogin = strtolower(trim($loginId));
        if ($normalizedLogin === '') {
            throw new InvalidArgumentException('Login identifier is required.');
        }

        $this->pdo->prepare(
            'DELETE FROM auth_activation_tokens WHERE officer_id = ? AND purpose = ? AND consumed_at IS NULL'
        )->execute([$officerId, $purpose]);

        $plainToken = bin2hex(random_bytes(24));
        $hash = hash('sha256', $plainToken);
        $expiresAt = gmdate('Y-m-d H:i:s', time() + $ttlSeconds);

        $ins = $this->pdo->prepare(
            'INSERT INTO auth_activation_tokens (officer_id, login_id, purpose, token_hash_sha256, issued_by_officer_id, expires_at)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $ins->execute([$officerId, $normalizedLogin, $purpose, $hash, $issuedByOfficerId, $expiresAt]);

        $this->logAudit($issuedByOfficerId, $officerId, 'TOKEN_ISSUED_' . $purpose, ['login_id' => $normalizedLogin], $ip);
        return $plainToken;
    }

    /**
     * @return array{token_id: int, officer_id: int, login_id: string, full_name: string, purpose: string}
     */
    public function inspectToken(string $plainToken, string $purpose): array
    {
        $hash = hash('sha256', trim($plainToken));
        $stmt = $this->pdo->prepare(
            'SELECT t.token_id, t.officer_id, t.login_id, t.purpose, o.full_name, o.is_active
             FROM auth_activation_tokens t
             INNER JOIN officers o ON o.officer_id = t.officer_id
             WHERE t.token_hash_sha256 = ? AND t.purpose = ? AND t.consumed_at IS NULL AND t.expires_at > UTC_TIMESTAMP()'
        );
        $stmt->execute([$hash, $purpose]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['is_active'] !== 1) {
            throw new RuntimeException('Activation or reset token is invalid or expired.', 400);
        }
        return [
            'token_id' => (int) $row['token_id'],
            'officer_id' => (int) $row['officer_id'],
            'login_id' => (string) $row['login_id'],
            'full_name' => (string) $row['full_name'],
            'purpose' => (string) $row['purpose'],
        ];
    }

    /**
     * @return array{officer_id: int, login_id: string, full_name: string, base32_secret: string, otpauth_uri: string, svg_qr: string}
     */
    /**
     * @return array{officer_id: int, login_id: string, full_name: string, totp_required: bool, base32_secret: string, otpauth_uri: string, svg_qr: string}
     */
    public function beginActivationEnrollment(string $plainToken): array
    {
        $tok = $this->inspectToken($plainToken, 'ACTIVATE');
        $oid = $tok['officer_id'];
        $totpRequired = $this->isTotpRequiredForOfficer($oid);
        if (!$totpRequired) {
            return [
                'officer_id' => $oid,
                'login_id' => $tok['login_id'],
                'full_name' => $tok['full_name'],
                'totp_required' => false,
                'base32_secret' => '',
                'otpauth_uri' => '',
                'svg_qr' => '',
            ];
        }

        $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64, is_verified FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$oid]);
        $row = $stmt->fetch();

        if (is_array($row) && (int) $row['is_verified'] === 0) {
            $secret = $this->crypto->decrypt((string) $row['encrypted_secret'], (string) $row['iv_b64'], (string) $row['tag_b64'], (string) $oid);
        } else {
            $secret = $this->totp->generateSecret();
            $this->totp->storeSecret($this->pdo, $this->crypto, $oid, $secret, false);
        }

        $uri = $this->totp->buildOtpAuthUri($tok['login_id'], $secret);
        return [
            'officer_id' => $oid,
            'login_id' => $tok['login_id'],
            'full_name' => $tok['full_name'],
            'totp_required' => true,
            'base32_secret' => $secret,
            'otpauth_uri' => $uri,
            'svg_qr' => QrSvgRenderer::render($uri),
        ];
    }

    /**
     * @return array{officer_id: int, login_id: string, recovery_codes: list<string>}
     */
    public function completeActivation(string $plainToken, string $password, string $totpCode, string $ip, ?int $now = null): array
    {
        if (strlen($password) < 12) {
            throw new InvalidArgumentException('Password must be at least 12 characters long.', 422);
        }
        $tok = $this->inspectToken($plainToken, 'ACTIVATE');
        $oid = $tok['officer_id'];
        $ts = $now ?? time();
        $totpRequired = $this->isTotpRequiredForOfficer($oid);
        $cleanTotp = trim($totpCode);
        $enrollTotp = $totpRequired || $cleanTotp !== '';

        $matchedSlice = null;
        if ($enrollTotp) {
            $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64 FROM auth_totp_secrets WHERE officer_id = ?');
            $stmt->execute([$oid]);
            $totpRow = $stmt->fetch();
            if (!is_array($totpRow)) {
                throw new RuntimeException('TOTP enrollment not initialized.', 400);
            }

            $secret = $this->crypto->decrypt((string) $totpRow['encrypted_secret'], (string) $totpRow['iv_b64'], (string) $totpRow['tag_b64'], (string) $oid);
            $matchedSlice = $this->totp->verifyCodeForSecret($secret, $cleanTotp, $ts);
            if ($matchedSlice === null) {
                throw new RuntimeException('Invalid authenticator verification code.', 422);
            }
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $this->pdo->beginTransaction();
        $recoveryCodes = [];
        try {
            if ($enrollTotp && $matchedSlice !== null) {
                $this->pdo->prepare(
                    'UPDATE auth_totp_secrets SET is_verified = 1, last_used_time_slice = ? WHERE officer_id = ?'
                )->execute([$matchedSlice, $oid]);
                $recoveryCodes = $this->totp->regenerateRecoveryCodes($this->pdo, $oid);
            } else {
                $this->pdo->prepare('DELETE FROM auth_totp_secrets WHERE officer_id = ? AND is_verified = 0')->execute([$oid]);
            }

            $this->pdo->prepare(
                'INSERT INTO auth_credentials (officer_id, login_id, password_hash, is_enabled, activated_at, password_updated_at)
                 VALUES (?, ?, ?, 1, UTC_TIMESTAMP(), UTC_TIMESTAMP())
                 ON DUPLICATE KEY UPDATE login_id = VALUES(login_id), password_hash = VALUES(password_hash), is_enabled = 1, password_updated_at = UTC_TIMESTAMP()'
            )->execute([$oid, $tok['login_id'], $hash]);

            $updTok = $this->pdo->prepare(
                'UPDATE auth_activation_tokens SET consumed_at = UTC_TIMESTAMP() WHERE token_id = ? AND consumed_at IS NULL'
            );
            $updTok->execute([$tok['token_id']]);
            if ($updTok->rowCount() !== 1) {
                throw new RuntimeException('Activation token already consumed.', 400);
            }

            $this->logAudit($oid, $oid, 'ACCOUNT_ACTIVATED', ['login_id' => $tok['login_id'], 'totp_enrolled' => $enrollTotp], $ip);
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return [
            'officer_id' => $oid,
            'login_id' => $tok['login_id'],
            'recovery_codes' => $recoveryCodes,
        ];
    }

    /**
     * @return array{officer_id: int, full_name: string, login_id: string}
     */
    public function login(string $loginId, string $password, string $totpCode, string $ip, ?int $now = null): array
    {
        $ts = $now ?? time();
        $normLogin = strtolower(trim($loginId));
        $loginKey = 'login:' . $normLogin;
        $ipKey = 'ip:' . $ip;

        $this->rateLimiter->checkOrFail($loginKey, 5, 900, $ts);
        $this->rateLimiter->checkOrFail($ipKey, 5, 900, $ts);

        $stmt = $this->pdo->prepare(
            'SELECT c.officer_id, c.login_id, c.password_hash, c.is_enabled, o.full_name, o.is_active
             FROM auth_credentials c
             INNER JOIN officers o ON o.officer_id = c.officer_id
             WHERE c.login_id = ?'
        );
        $stmt->execute([$normLogin]);
        $row = $stmt->fetch();

        $ok = is_array($row)
            && (int) $row['is_enabled'] === 1
            && (int) $row['is_active'] === 1
            && password_verify($password, (string) $row['password_hash'])
            && $this->totp->verifyAndConsume($this->pdo, $this->crypto, (int) $row['officer_id'], $totpCode, $ts);

        if (!$ok) {
            $this->rateLimiter->recordFailure($loginKey, 5, 900, $ts);
            $this->rateLimiter->recordFailure($ipKey, 5, 900, $ts);
            throw new RuntimeException(self::GENERIC_LOGIN_ERROR, 401);
        }

        $this->rateLimiter->clear($loginKey);
        $this->rateLimiter->clear($ipKey);
        $oid = (int) $row['officer_id'];
        $this->logAudit($oid, $oid, 'LOGIN_SUCCESS', [], $ip);

        return [
            'officer_id' => $oid,
            'full_name' => (string) $row['full_name'],
            'login_id' => (string) $row['login_id'],
        ];
    }

    /**
     * V4 password-only /login step, returning next TOTP gate state.
     *
     * @return array{officer_id: int, full_name: string, login_id: string, totp_state: string}
     */
    public function loginPasswordOnly(string $loginId, string $password, string $ip, ?int $now = null): array
    {
        $ts = $now ?? time();
        $normLogin = strtolower(trim($loginId));
        $loginKey = 'login:' . $normLogin;
        $ipKey = 'ip:' . $ip;

        $this->rateLimiter->checkOrFail($loginKey, 5, 900, $ts);
        $this->rateLimiter->checkOrFail($ipKey, 5, 900, $ts);

        $stmt = $this->pdo->prepare(
            'SELECT c.officer_id, c.login_id, c.password_hash, c.is_enabled, o.full_name, o.is_active
             FROM auth_credentials c
             INNER JOIN officers o ON o.officer_id = c.officer_id
             WHERE c.login_id = ?'
        );
        $stmt->execute([$normLogin]);
        $row = $stmt->fetch();

        $ok = is_array($row)
            && (int) $row['is_enabled'] === 1
            && (int) $row['is_active'] === 1
            && password_verify($password, (string) $row['password_hash']);

        if (!$ok) {
            $this->rateLimiter->recordFailure($loginKey, 5, 900, $ts);
            $this->rateLimiter->recordFailure($ipKey, 5, 900, $ts);
            throw new RuntimeException(self::GENERIC_LOGIN_ERROR, 401);
        }

        $this->rateLimiter->clear($loginKey);
        $this->rateLimiter->clear($ipKey);
        $oid = (int) $row['officer_id'];

        $totpStmt = $this->pdo->prepare('SELECT is_verified FROM auth_totp_secrets WHERE officer_id = ?');
        $totpStmt->execute([$oid]);
        $hasTotp = (int) ($totpStmt->fetchColumn() ?: 0) === 1;
        if ($hasTotp) {
            $totpState = 'PENDING_VERIFY';
        } elseif ($this->isTotpRequiredForOfficer($oid)) {
            $totpState = 'PENDING_SETUP';
        } else {
            $totpState = 'SKIPPED_PIC';
        }

        $this->logAudit($oid, $oid, 'LOGIN_PASSWORD_OK', ['totp_state' => $totpState], $ip);
        return [
            'officer_id' => $oid,
            'full_name' => (string) $row['full_name'],
            'login_id' => (string) $row['login_id'],
            'totp_state' => $totpState,
        ];
    }

    /** @var list<string> */
    public const TOTP_MODES = ['super_admin_only', 'steering_and_super_admin', 'all_users'];

    public function getTotpEnforcementMode(): string
    {
        try {
            $stmt = $this->pdo->prepare("SELECT setting_value FROM v4_system_settings WHERE setting_key = 'totp_enforcement_mode' LIMIT 1");
            $stmt->execute();
            $val = (string) ($stmt->fetchColumn() ?: '');
            if (in_array($val, self::TOTP_MODES, true)) {
                return $val;
            }
        } catch (\Throwable) {
            // Table may not exist yet before migration 016
        }
        return 'super_admin_only';
    }

    public function setTotpEnforcementMode(string $mode, int $actorOfficerId, string $ip): void
    {
        $aliases = ['all_required' => 'all_users', 'optional' => 'super_admin_only'];
        $mode = $aliases[$mode] ?? $mode;
        if (!in_array($mode, self::TOTP_MODES, true)) {
            throw new InvalidArgumentException('Invalid TOTP enforcement mode.', 422);
        }
        $this->pdo->prepare(
            "INSERT INTO v4_system_settings (setting_key, setting_value, updated_by_officer_id)
             VALUES ('totp_enforcement_mode', ?, ?)
             ON DUPLICATE KEY UPDATE setting_value = VALUES(setting_value), updated_by_officer_id = VALUES(updated_by_officer_id)"
        )->execute([$mode, $actorOfficerId]);
        $this->logAudit($actorOfficerId, $actorOfficerId, 'TOTP_POLICY_UPDATED', ['mode' => $mode], $ip);
    }

    /**
     * @param list<string> $roles
     */
    public function isTotpRequiredForRoles(array $roles): bool
    {
        return match ($this->getTotpEnforcementMode()) {
            'all_users' => true,
            'steering_and_super_admin' => Rbac::isSuperAdmin($roles) || Rbac::isSteeringCommittee($roles),
            default => Rbac::isSuperAdmin($roles),
        };
    }

    public function isTotpRequiredForOfficer(int $officerId): bool
    {
        $stmt = $this->pdo->prepare(
            'SELECT role_code FROM officer_roles WHERE officer_id = ? AND (valid_until IS NULL OR valid_until >= UTC_TIMESTAMP())'
        );
        $stmt->execute([$officerId]);
        $roles = array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
        return $this->isTotpRequiredForRoles($roles);
    }

    public function verifySessionTotpOrRecovery(int $officerId, string $codeOrRecovery, string $ip, ?int $now = null): bool
    {
        $ts = $now ?? time();
        $key = 'totp_verify:' . $officerId;
        $this->rateLimiter->checkOrFail($key, 5, 900, $ts);

        $clean = trim($codeOrRecovery);
        $ok = $this->totp->verifyAndConsume($this->pdo, $this->crypto, $officerId, $clean, $ts)
            || $this->consumeRecoveryCode($officerId, $clean);
        if (!$ok) {
            $this->rateLimiter->recordFailure($key, 5, 900, $ts);
            throw new RuntimeException(self::GENERIC_LOGIN_ERROR, 401);
        }
        $this->rateLimiter->clear($key);
        $this->logAudit($officerId, $officerId, 'TOTP_VERIFIED', [], $ip);
        return true;
    }

    /**
     * @return array{officer_id: int, full_name: string, base32_secret: string, otpauth_uri: string, svg_qr: string}
     */
    public function beginOfficerTotpEnrollment(int $officerId): array
    {
        $oStmt = $this->pdo->prepare('SELECT o.full_name, COALESCE(c.login_id, o.full_name) AS login_id FROM officers o LEFT JOIN auth_credentials c ON c.officer_id = o.officer_id WHERE o.officer_id = ?');
        $oStmt->execute([$officerId]);
        $off = $oStmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($off)) {
            throw new RuntimeException('Officer not found.', 404);
        }
        $loginId = (string) $off['login_id'];
        $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64 FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$officerId]);
        $existing = $stmt->fetch(PDO::FETCH_ASSOC);
        if (is_array($existing)) {
            $secret = $this->crypto->decrypt((string) $existing['encrypted_secret'], (string) $existing['iv_b64'], (string) $existing['tag_b64'], (string) $officerId);
        } else {
            $secret = $this->totp->generateSecret();
            $this->totp->storeSecret($this->pdo, $this->crypto, $officerId, $secret, false);
        }
        $uri = $this->totp->buildOtpAuthUri($loginId, $secret);
        return [
            'officer_id' => $officerId,
            'full_name' => (string) $off['full_name'],
            'base32_secret' => $secret,
            'otpauth_uri' => $uri,
            'svg_qr' => QrSvgRenderer::render($uri),
        ];
    }

    /**
     * @return list<string>
     */
    public function completeOfficerTotpEnrollment(int $officerId, string $totpCode, string $ip): array
    {
        $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64 FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$officerId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            throw new RuntimeException('TOTP enrollment not initialized.', 400);
        }
        $secret = $this->crypto->decrypt((string) $row['encrypted_secret'], (string) $row['iv_b64'], (string) $row['tag_b64'], (string) $officerId);
        $matchedSlice = $this->totp->verifyCodeForSecret($secret, $totpCode, time());
        if ($matchedSlice === null) {
            throw new RuntimeException('Invalid 6-digit authenticator code.', 422);
        }
        $this->pdo->prepare('UPDATE auth_totp_secrets SET is_verified = 1, last_used_time_slice = ? WHERE officer_id = ?')
            ->execute([$matchedSlice, $officerId]);
        $codes = $this->totp->regenerateRecoveryCodes($this->pdo, $officerId);
        $this->logAudit($officerId, $officerId, 'TOTP_ENROLLED', [], $ip);
        return $codes;
    }

    public function resetPasswordSelfService(
        string $loginId,
        string $totpCode,
        string $recoveryCode,
        string $newPassword,
        string $ip,
        ?int $now = null
    ): void {
        if (strlen($newPassword) < 12) {
            throw new InvalidArgumentException('Password must be at least 12 characters long.', 422);
        }
        $ts = $now ?? time();
        $normLogin = strtolower(trim($loginId));
        $rateKey = 'recover:' . $normLogin;
        $this->rateLimiter->checkOrFail($rateKey, 5, 900, $ts);

        $stmt = $this->pdo->prepare(
            'SELECT c.officer_id, c.is_enabled, o.is_active
             FROM auth_credentials c
             INNER JOIN officers o ON o.officer_id = c.officer_id
             WHERE c.login_id = ?'
        );
        $stmt->execute([$normLogin]);
        $row = $stmt->fetch();

        $oid = is_array($row) ? (int) $row['officer_id'] : 0;
        $ok = is_array($row)
            && (int) $row['is_enabled'] === 1
            && (int) $row['is_active'] === 1
            && $this->totp->verifyAndConsume($this->pdo, $this->crypto, $oid, $totpCode, $ts)
            && $this->totp->consumeRecoveryCode($this->pdo, $oid, $recoveryCode);

        if (!$ok) {
            $this->rateLimiter->recordFailure($rateKey, 5, 900, $ts);
            throw new RuntimeException('Recovery verification failed.', 401);
        }

        $this->rateLimiter->clear($rateKey);
        $this->pdo->prepare('UPDATE auth_credentials SET password_hash = ?, password_updated_at = UTC_TIMESTAMP() WHERE officer_id = ?')
            ->execute([password_hash($newPassword, PASSWORD_ARGON2ID), $oid]);
        $this->revokeAllSessions($oid);
        $this->logAudit($oid, $oid, 'PASSWORD_RESET_SELF', [], $ip);
    }

    public function resetPasswordWithToken(string $plainToken, string $newPassword, string $ip): void
    {
        if (strlen($newPassword) < 12) {
            throw new InvalidArgumentException('Password must be at least 12 characters long.', 422);
        }
        $tok = $this->inspectToken($plainToken, 'RESET');
        $oid = $tok['officer_id'];

        $this->pdo->prepare('UPDATE auth_credentials SET password_hash = ?, password_updated_at = UTC_TIMESTAMP() WHERE officer_id = ?')
            ->execute([password_hash($newPassword, PASSWORD_ARGON2ID), $oid]);
        $this->pdo->prepare('UPDATE auth_activation_tokens SET consumed_at = UTC_TIMESTAMP() WHERE token_id = ?')
            ->execute([$tok['token_id']]);
        $this->revokeAllSessions($oid);
        $this->logAudit($oid, $oid, 'PASSWORD_RESET_ADMIN_TOKEN', [], $ip);
    }

    public function resetTotpDevice(int $targetOfficerId, int $actorOfficerId, string $loginId, string $ip): string
    {
        $this->revokeAllSessions($targetOfficerId);
        $this->pdo->prepare('DELETE FROM auth_recovery_codes WHERE officer_id = ?')->execute([$targetOfficerId]);
        $this->pdo->prepare('DELETE FROM auth_totp_secrets WHERE officer_id = ?')->execute([$targetOfficerId]);
        $token = $this->issueToken($targetOfficerId, $loginId, 'ACTIVATE', $actorOfficerId, 172800, $ip);
        $this->logAudit($actorOfficerId, $targetOfficerId, 'TOTP_RESET_BY_ADMIN', [], $ip);
        return $token;
    }

    public function deactivateOfficer(int $targetOfficerId, int $actorOfficerId, string $ip): void
    {
        $this->pdo->prepare('UPDATE officers SET is_active = 0 WHERE officer_id = ?')->execute([$targetOfficerId]);
        $this->pdo->prepare('UPDATE auth_credentials SET is_enabled = 0 WHERE officer_id = ?')->execute([$targetOfficerId]);
        $this->pdo->prepare('UPDATE auth_activation_tokens SET consumed_at = UTC_TIMESTAMP() WHERE officer_id = ? AND consumed_at IS NULL')
            ->execute([$targetOfficerId]);
        $this->revokeAllSessions($targetOfficerId);
        $this->logAudit($actorOfficerId, $targetOfficerId, 'OFFICER_DEACTIVATED', [], $ip);
    }

    public function revokeAllSessions(int $officerId): void
    {
        $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = UTC_TIMESTAMP() WHERE officer_id = ? AND revoked_at IS NULL')
            ->execute([$officerId]);
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function logAudit(?int $actorOfficerId, ?int $targetOfficerId, string $eventType, array $detail, string $ip): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO security_audit_logs (actor_officer_id, target_officer_id, event_type, detail_json, ip_address)
             VALUES (?, ?, ?, ?, ?)'
        );
        $stmt->execute([$actorOfficerId, $targetOfficerId, $eventType, json_encode($detail, JSON_THROW_ON_ERROR), $ip]);
    }
}
