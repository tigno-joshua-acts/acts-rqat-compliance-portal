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
    public function beginActivationEnrollment(string $plainToken): array
    {
        $tok = $this->inspectToken($plainToken, 'ACTIVATE');
        $oid = $tok['officer_id'];

        $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64, is_verified FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$oid]);
        $row = $stmt->fetch();

        if (is_array($row) && (int) $row['is_verified'] === 0) {
            $secret = $this->crypto->decrypt((string) $row['encrypted_secret'], (string) $row['iv_b64'], (string) $row['tag_b64']);
        } else {
            $secret = $this->totp->generateSecret();
            $this->totp->storeSecret($this->pdo, $this->crypto, $oid, $secret, false);
        }

        $uri = $this->totp->buildOtpAuthUri($tok['login_id'], $secret);
        return [
            'officer_id' => $oid,
            'login_id' => $tok['login_id'],
            'full_name' => $tok['full_name'],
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

        $stmt = $this->pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64 FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$oid]);
        $totpRow = $stmt->fetch();
        if (!is_array($totpRow)) {
            throw new RuntimeException('TOTP enrollment not initialized.', 400);
        }

        $secret = $this->crypto->decrypt((string) $totpRow['encrypted_secret'], (string) $totpRow['iv_b64'], (string) $totpRow['tag_b64']);
        $matchedSlice = $this->totp->verifyCodeForSecret($secret, $totpCode, $ts);
        if ($matchedSlice === null) {
            throw new RuntimeException('Invalid authenticator verification code.', 422);
        }

        $hash = password_hash($password, PASSWORD_ARGON2ID);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->prepare(
                'UPDATE auth_totp_secrets SET is_verified = 1, last_used_time_slice = ? WHERE officer_id = ?'
            )->execute([$matchedSlice, $oid]);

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

            $recoveryCodes = $this->totp->regenerateRecoveryCodes($this->pdo, $oid);
            $this->logAudit($oid, $oid, 'ACCOUNT_ACTIVATED', ['login_id' => $tok['login_id']], $ip);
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

        $this->rateLimiter->checkOrFail($loginKey, 10, 900, $ts);
        $this->rateLimiter->checkOrFail($ipKey, 10, 900, $ts);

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
            $this->rateLimiter->recordFailure($loginKey, 10, 900, $ts);
            $this->rateLimiter->recordFailure($ipKey, 10, 900, $ts);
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
        $this->rateLimiter->checkOrFail($rateKey, 10, 900, $ts);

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
            $this->rateLimiter->recordFailure($rateKey, 10, 900, $ts);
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
