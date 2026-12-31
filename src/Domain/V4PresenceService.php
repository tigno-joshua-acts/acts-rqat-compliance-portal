<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;

/**
 * Lightweight MySQL/MariaDB 15s heartbeat presence tracker (45s active window).
 */
final class V4PresenceService
{
    public const ACTIVE_WINDOW_SECONDS = 45;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function ping(int $sessionId, int $officerId, string $currentPath, ?int $now = null): void
    {
        $ts = $now ?? time();
        $nowSql = gmdate('Y-m-d H:i:s', $ts);
        $path = $this->normalizePath($currentPath);
        $sidBin = pack('J', $sessionId);

        $stmt = $this->pdo->prepare(
            'INSERT INTO v4_page_presence (session_id, officer_id, current_path, last_seen_at)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                officer_id = VALUES(officer_id),
                last_seen_at = VALUES(last_seen_at)'
        );
        $stmt->execute([$sidBin, $officerId, $path, $nowSql]);

        $pruneBefore = gmdate('Y-m-d H:i:s', $ts - 300);
        $this->pdo->prepare('DELETE FROM v4_page_presence WHERE last_seen_at < ?')->execute([$pruneBefore]);
    }

    /**
     * @return list<array{officer_id: int, full_name: string, initials: string, last_seen_at: string}>
     */
    public function listActiveViewers(string $currentPath, ?int $now = null): array
    {
        $ts = $now ?? time();
        $cutoffSql = gmdate('Y-m-d H:i:s', $ts - self::ACTIVE_WINDOW_SECONDS);
        $path = $this->normalizePath($currentPath);

        $stmt = $this->pdo->prepare(
            'SELECT o.officer_id, o.full_name, MAX(p.last_seen_at) AS last_seen_at
             FROM v4_page_presence p
             INNER JOIN officers o ON o.officer_id = p.officer_id
             WHERE p.current_path = ? AND p.last_seen_at >= ? AND o.is_active = 1
             GROUP BY o.officer_id, o.full_name
             ORDER BY last_seen_at DESC'
        );
        $stmt->execute([$path, $cutoffSql]);

        $out = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $name = (string) $row['full_name'];
            $out[] = [
                'officer_id' => (int) $row['officer_id'],
                'full_name' => $name,
                'initials' => $this->initials($name),
                'last_seen_at' => (string) $row['last_seen_at'],
            ];
        }
        return $out;
    }

    public function clearSessionPresence(int $sessionId): void
    {
        $this->pdo->prepare('DELETE FROM v4_page_presence WHERE session_id = ?')->execute([pack('J', $sessionId)]);
    }

    private function normalizePath(string $path): string
    {
        $p = (string) (parse_url($path, PHP_URL_PATH) ?: '/');
        return substr($p === '' ? '/' : $p, 0, 128);
    }

    private function initials(string $fullName): string
    {
        $parts = preg_split('/[\s,]+/', trim($fullName)) ?: [];
        $letters = '';
        foreach ($parts as $part) {
            if ($part !== '') {
                $letters .= strtoupper($part[0]);
            }
            if (strlen($letters) >= 2) {
                break;
            }
        }
        return $letters !== '' ? $letters : 'U';
    }
}
