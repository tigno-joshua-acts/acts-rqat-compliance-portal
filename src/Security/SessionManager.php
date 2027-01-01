<?php
declare(strict_types=1);

namespace App\Security;

use PDO;

final class SessionManager
{
    public const COOKIE_NAME = 'rqat_sid';
    public const IDLE_SECONDS = 1800;
    public const ABS_SECONDS = 28800;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{plain_token: string, csrf_token: string, officer_id: int}
     */
    public function create(int $officerId, string $ip, string $userAgent, ?int $now = null, string $totpState = 'VERIFIED'): array
    {
        $ts = $now ?? time();
        $plainToken = bin2hex(random_bytes(32));
        $tokenHash = hash('sha256', $plainToken);
        $csrf = bin2hex(random_bytes(32));
        $idleExp = gmdate('Y-m-d H:i:s', $ts + self::IDLE_SECONDS);
        $absExp = gmdate('Y-m-d H:i:s', $ts + self::ABS_SECONDS);
        $ua = substr($userAgent, 0, 250);

        $stmt = $this->pdo->prepare(
            'INSERT INTO auth_sessions (officer_id, token_hash_sha256, csrf_token, ip_address, user_agent, idle_expires_at, abs_expires_at, step_up_verified_at, totp_state)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stepUpSql = $totpState === 'VERIFIED' ? gmdate('Y-m-d H:i:s', $ts) : null;
        $stmt->execute([$officerId, $tokenHash, $csrf, $ip, $ua, $idleExp, $absExp, $stepUpSql, $totpState]);

        return [
            'plain_token' => $plainToken,
            'csrf_token' => $csrf,
            'officer_id' => $officerId,
            'totp_state' => $totpState,
        ];
    }

    /**
     * @return array{session_id: int, officer_id: int, full_name: string, csrf_token: string, active_cycle_id: int|null, roles: list<string>, dual_hat_conflict_keys: list<string>, step_up_age_seconds: int|null, totp_state: string}|null
     */
    public function validateAndTouch(string $plainToken, ?int $now = null): ?array
    {
        return $this->loadAndVerifySession($plainToken, $now ?? time(), true);
    }

    /**
     * Read-only validation (used by 15s presence heartbeat so idle timeout is preserved).
     *
     * @return array{session_id: int, officer_id: int, full_name: string, csrf_token: string, active_cycle_id: int|null, roles: list<string>, dual_hat_conflict_keys: list<string>, step_up_age_seconds: int|null, totp_state: string}|null
     */
    public function validateReadOnly(string $plainToken, ?int $now = null): ?array
    {
        return $this->loadAndVerifySession($plainToken, $now ?? time(), false);
    }

    public function setActiveCycle(int $sessionId, int $cycleId): void
    {
        $this->pdo->prepare('UPDATE auth_sessions SET active_cycle_id = ? WHERE session_id = ? AND revoked_at IS NULL')
            ->execute([$cycleId, $sessionId]);
    }

    public function updateTotpState(int $sessionId, string $totpState, bool $markStepUp = false, ?int $now = null): void
    {
        if ($markStepUp) {
            $nowSql = gmdate('Y-m-d H:i:s', $now ?? time());
            $this->pdo->prepare('UPDATE auth_sessions SET totp_state = ?, step_up_verified_at = ? WHERE session_id = ? AND revoked_at IS NULL')
                ->execute([$totpState, $nowSql, $sessionId]);
            return;
        }
        $this->pdo->prepare('UPDATE auth_sessions SET totp_state = ? WHERE session_id = ? AND revoked_at IS NULL')
            ->execute([$totpState, $sessionId]);
    }

    /**
     * @return array{session_id: int, officer_id: int, full_name: string, csrf_token: string, roles: list<string>, dual_hat_conflict_keys: list<string>, step_up_age_seconds: int|null, totp_state: string}|null
     */
    private function loadAndVerifySession(string $plainToken, int $ts, bool $touchIdle): ?array
    {
        if (trim($plainToken) === '') {
            return null;
        }
        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        $hash = hash('sha256', $plainToken);

        $stmt = $this->pdo->prepare(
            'SELECT s.session_id, s.officer_id, s.csrf_token, s.active_cycle_id, s.idle_expires_at, s.abs_expires_at, s.step_up_verified_at, s.totp_state,
                    CASE WHEN s.step_up_verified_at IS NULL THEN NULL ELSE TIMESTAMPDIFF(SECOND, s.step_up_verified_at, ?) END AS step_up_age_sec,
                    o.full_name, o.dual_hat_conflict_keys, o.is_active
             FROM auth_sessions s
             INNER JOIN officers o ON o.officer_id = s.officer_id
             WHERE s.token_hash_sha256 = ? AND s.revoked_at IS NULL'
        );
        $stmt->execute([$nowSql, $hash]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['is_active'] !== 1) {
            return null;
        }

        if ((string) $row['idle_expires_at'] <= $nowSql || (string) $row['abs_expires_at'] <= $nowSql) {
            $this->revokeById((int) $row['session_id'], $nowSql);
            return null;
        }

        if ($touchIdle) {
            $nextIdle = gmdate('Y-m-d H:i:s', min($ts + self::IDLE_SECONDS, strtotime((string) $row['abs_expires_at'] . ' UTC') ?: ($ts + self::IDLE_SECONDS)));
            $this->pdo->prepare('UPDATE auth_sessions SET idle_expires_at = ? WHERE session_id = ?')
                ->execute([$nextIdle, (int) $row['session_id']]);
        }

        $roleStmt = $this->pdo->prepare(
            'SELECT role_code, valid_until FROM officer_roles WHERE officer_id = ?'
        );
        $roleStmt->execute([(int) $row['officer_id']]);
        $roles = [];
        foreach ($roleStmt->fetchAll() as $r) {
            if ($r['valid_until'] !== null && (string) $r['valid_until'] <= $nowSql) {
                continue;
            }
            $roles[] = (string) $r['role_code'];
        }

        $conflicts = json_decode((string) $row['dual_hat_conflict_keys'], true);
        return [
            'session_id' => (int) $row['session_id'],
            'officer_id' => (int) $row['officer_id'],
            'full_name' => (string) $row['full_name'],
            'csrf_token' => (string) $row['csrf_token'],
            'active_cycle_id' => $row['active_cycle_id'] !== null ? (int) $row['active_cycle_id'] : null,
            'roles' => $roles,
            'dual_hat_conflict_keys' => is_array($conflicts) ? $conflicts : [],
            'step_up_age_seconds' => $row['step_up_age_sec'] !== null ? (int) $row['step_up_age_sec'] : null,
            'totp_state' => (string) ($row['totp_state'] ?? 'VERIFIED'),
        ];
    }

    public function markStepUpVerified(int $sessionId, ?int $now = null): void
    {
        $nowSql = gmdate('Y-m-d H:i:s', $now ?? time());
        $this->pdo->prepare('UPDATE auth_sessions SET step_up_verified_at = ? WHERE session_id = ? AND revoked_at IS NULL')
            ->execute([$nowSql, $sessionId]);
    }

    public function revokeByToken(string $plainToken, ?int $now = null): void
    {
        if (trim($plainToken) === '') {
            return;
        }
        $nowSql = gmdate('Y-m-d H:i:s', $now ?? time());
        $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = ? WHERE token_hash_sha256 = ? AND revoked_at IS NULL')
            ->execute([$nowSql, hash('sha256', $plainToken)]);
    }

    /**
     * @return array{expires: int, path: string, secure: bool, httponly: bool, samesite: string}
     */
    public static function cookieOptions(bool $isHttps, int $ttlSeconds = self::ABS_SECONDS): array
    {
        return [
            'expires' => $ttlSeconds > 0 ? (time() + $ttlSeconds) : (time() - 3600),
            'path' => '/',
            'secure' => $isHttps,
            'httponly' => true,
            'samesite' => 'Lax',
        ];
    }

    private function revokeById(int $sessionId, string $nowSql): void
    {
        $this->pdo->prepare('UPDATE auth_sessions SET revoked_at = ? WHERE session_id = ? AND revoked_at IS NULL')
            ->execute([$nowSql, $sessionId]);
    }
}
