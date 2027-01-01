<?php
declare(strict_types=1);

namespace App\Security;

use PDO;
use RuntimeException;

final class RateLimiter
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function checkOrFail(string $rateKey, int $maxAttempts = 10, int $windowSeconds = 900, ?int $now = null): void
    {
        $ts = $now ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        $stmt = $this->pdo->prepare(
            'SELECT attempts,
                    TIMESTAMPDIFF(SECOND, window_started_at, ?) AS elapsed_sec,
                    CASE WHEN locked_until IS NOT NULL AND locked_until > ? THEN 1 ELSE 0 END AS is_locked
             FROM auth_rate_limits WHERE rate_key = ?'
        );
        $stmt->execute([$nowSql, $nowSql, $rateKey]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return;
        }
        if ((int) $row['is_locked'] === 1) {
            $this->logRateLimit($rateKey);
            throw new RuntimeException('Too many failed attempts. Please try again later.', 429);
        }
        if ((int) $row['elapsed_sec'] <= $windowSeconds && (int) $row['attempts'] >= $maxAttempts) {
            $this->logRateLimit($rateKey);
            throw new RuntimeException('Too many failed attempts. Please try again later.', 429);
        }
    }

    private function logRateLimit(string $rateKey): void
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1');
        $stmt = $this->pdo->prepare(
            'INSERT INTO security_audit_logs (actor_officer_id, event_type, detail_json, ip_address)
             VALUES (NULL, \'RATE_LIMITED_429\', ?, ?)'
        );
        $stmt->execute([
            json_encode(['rate_key' => $rateKey], JSON_UNESCAPED_SLASHES),
            $ip,
        ]);
    }

    public function recordFailure(string $rateKey, int $maxAttempts = 10, int $windowSeconds = 900, ?int $now = null): void
    {
        $ts = $now ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        $stmt = $this->pdo->prepare(
            'SELECT attempts, TIMESTAMPDIFF(SECOND, window_started_at, ?) AS elapsed_sec
             FROM auth_rate_limits WHERE rate_key = ?'
        );
        $stmt->execute([$nowSql, $rateKey]);
        $row = $stmt->fetch();

        if (!is_array($row) || (int) $row['elapsed_sec'] > $windowSeconds) {
            $ins = $this->pdo->prepare(
                'INSERT INTO auth_rate_limits (rate_key, attempts, window_started_at, locked_until)
                 VALUES (?, 1, ?, NULL)
                 ON DUPLICATE KEY UPDATE attempts = 1, window_started_at = VALUES(window_started_at), locked_until = NULL'
            );
            $ins->execute([$rateKey, $nowSql]);
            return;
        }

        $nextAttempts = (int) $row['attempts'] + 1;
        $lockedUntil = $nextAttempts >= $maxAttempts ? gmdate('Y-m-d H:i:s', $ts + $windowSeconds) : null;
        $upd = $this->pdo->prepare('UPDATE auth_rate_limits SET attempts = ?, locked_until = ? WHERE rate_key = ?');
        $upd->execute([$nextAttempts, $lockedUntil, $rateKey]);
    }

    public function clear(string $rateKey): void
    {
        $this->pdo->prepare('DELETE FROM auth_rate_limits WHERE rate_key = ?')->execute([$rateKey]);
    }
}
