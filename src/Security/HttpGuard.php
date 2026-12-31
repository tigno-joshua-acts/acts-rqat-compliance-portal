<?php
declare(strict_types=1);

namespace App\Security;

use RuntimeException;

final class HttpGuard
{
    /**
     * @return array<string, string>
     */
    public static function securityHeaders(bool $isHttps = false): array
    {
        $headers = [
            'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
            'X-Frame-Options' => 'DENY',
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'strict-origin-when-cross-origin',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'Cache-Control' => 'no-store',
        ];
        if ($isHttps) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }
        return $headers;
    }

    public static function emitSecurityHeaders(bool $isHttps = false): void
    {
        foreach (self::securityHeaders($isHttps) as $name => $value) {
            header($name . ': ' . $value);
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function requireCsrf(array $session, ?string $providedToken): void
    {
        $expected = (string) ($session['csrf_token'] ?? '');
        if ($expected === '' || $providedToken === null || !hash_equals($expected, $providedToken)) {
            throw new RuntimeException('Invalid or missing CSRF token.', 403);
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function requireRole(array $session, string ...$allowedRoles): void
    {
        $roles = $session['roles'] ?? [];
        if (is_array($roles)) {
            foreach ($allowedRoles as $role) {
                if (in_array($role, $roles, true)) {
                    return;
                }
            }
        }
        throw new RuntimeException('Forbidden: insufficient role permissions.', 403);
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function requireFreshStepUp(array $session, int $maxAgeSeconds = 300): void
    {
        $age = $session['step_up_age_seconds'] ?? null;
        if (!is_int($age) || $age < 0 || $age > $maxAgeSeconds) {
            throw new RuntimeException('STEP_UP_REQUIRED', 403);
        }
    }

    /**
     * @param array<string, mixed> $session
     */
    public static function authenticatedOfficerId(array $session): int
    {
        $oid = (int) ($session['officer_id'] ?? 0);
        if ($oid <= 0) {
            throw new RuntimeException('Unauthenticated session.', 401);
        }
        return $oid;
    }
}
