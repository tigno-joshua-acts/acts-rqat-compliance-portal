<?php
declare(strict_types=1);

namespace App\Security;

use PDO;
use RuntimeException;

final class Rbac
{
    /** @var list<string> */
    public const STEERING_ROLES = [
        'CHAIRPERSON',
        'CO_CHAIR_DEAN',
        'SECRETARIAT',
        'MIS_ADMIN',
        'SUPER_ADMIN',
        'PROGRAM_CHAIR',
        'PRESIDENT_BOT',
        'BOT_MEMBER',
    ];

    /**
     * @param list<string> $roles
     */
    public static function isSteeringCommittee(array $roles): bool
    {
        foreach ($roles as $r) {
            if (in_array((string) $r, self::STEERING_ROLES, true)) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param list<string> $roles
     */
    public static function isSuperAdmin(array $roles): bool
    {
        return in_array('MIS_ADMIN', $roles, true) || in_array('SUPER_ADMIN', $roles, true);
    }

    /**
     * @param list<string> $roles
     */
    public static function canResetPasswordsOrTotp(array $roles): bool
    {
        return self::isSuperAdmin($roles);
    }

    /**
     * @param list<string> $roles
     */
    public static function canManageCycles(array $roles): bool
    {
        return in_array('MIS_ADMIN', $roles, true)
            || in_array('SUPER_ADMIN', $roles, true)
            || in_array('SECRETARIAT', $roles, true);
    }

    /**
     * @param list<string> $roles
     */
    public static function canToggleOfficerActive(array $roles): bool
    {
        return in_array('MIS_ADMIN', $roles, true) || in_array('CHAIRPERSON', $roles, true);
    }

    /**
     * Enforces institute_scope on PROGRAM_CHAIR-only actors for Part II mutations.
     * Unrestricted steering roles bypass this check; scoped PROGRAM_CHAIRs are blocked
     * from Part I (INSTITUTIONAL/ALL), global instrument_sections edits, and other institutes.
     *
     * @param list<string> $roles
     */
    public static function requireProgramChairScope(
        PDO $pdo,
        int $officerId,
        array $roles,
        string $programScope,
        bool $isGlobalSectionEdit = false
    ): void {
        if (!in_array('PROGRAM_CHAIR', $roles, true)) {
            return;
        }
        foreach ($roles as $r) {
            if ($r !== 'PROGRAM_CHAIR' && in_array((string) $r, self::STEERING_ROLES, true)) {
                return;
            }
        }
        if ($officerId <= 0) {
            return;
        }
        $stmt = $pdo->prepare(
            "SELECT institute_scope
             FROM officer_roles
             WHERE officer_id = ? AND role_code = 'PROGRAM_CHAIR'
               AND (valid_until IS NULL OR valid_until >= CURDATE())"
        );
        $stmt->execute([$officerId]);
        $scopes = $stmt->fetchAll(PDO::FETCH_COLUMN);
        if (!is_array($scopes) || $scopes === []) {
            return;
        }
        $allowedInstitutes = [];
        foreach ($scopes as $sc) {
            $norm = strtoupper(trim((string) $sc));
            if ($norm === '' || $norm === 'ALL') {
                return;
            }
            $allowedInstitutes[] = $norm;
        }
        if ($isGlobalSectionEdit) {
            throw new RuntimeException('Scoped Program Chairs cannot modify global instrument sections.', 403);
        }
        $progs = array_values(array_filter(array_map(
            static fn (string $p): string => strtoupper(trim($p)),
            explode(',', $programScope)
        ), static fn (string $p): bool => $p !== ''));
        if ($progs === [] || in_array('INSTITUTIONAL', $progs, true) || in_array('ALL', $progs, true)) {
            throw new RuntimeException('Scoped Program Chairs cannot modify Part I or institutional items.', 403);
        }
        $placeholders = implode(',', array_fill(0, count($progs), '?'));
        $piStmt = $pdo->prepare(
            "SELECT pi.program_code, i.code AS institute_code
             FROM program_institutes pi
             JOIN institutes i ON i.institute_id = pi.institute_id
             WHERE pi.program_code IN ({$placeholders})"
        );
        $piStmt->execute($progs);
        $map = [];
        foreach ($piStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $map[strtoupper((string) $row['program_code'])] = strtoupper((string) $row['institute_code']);
        }
        foreach ($progs as $prog) {
            $inst = $map[$prog] ?? '';
            if ($inst === '' || !in_array($inst, $allowedInstitutes, true)) {
                throw new RuntimeException("Forbidden: program {$prog} is outside your institute scope.", 403);
            }
        }
    }
}
