<?php
declare(strict_types=1);

namespace App\Security;

final class V4Rbac
{
    /** @var list<string> */
    public const STEERING_ROLES = [
        'CHAIRPERSON',
        'CO_CHAIR_DEAN',
        'SECRETARIAT',
        'MIS_ADMIN',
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
    public static function canToggleOfficerActive(array $roles): bool
    {
        return in_array('MIS_ADMIN', $roles, true) || in_array('CHAIRPERSON', $roles, true);
    }
}
