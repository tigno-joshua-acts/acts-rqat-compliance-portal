<?php

declare(strict_types=1);

namespace App\Domain;

use PDO;

final class LoadInventoryService
{
    public const MAX_UNITS = 24.0;
    public const MAX_CONTACT_HOURS = 30.0;
    public const STANDARD_FT_CONTACT_HOURS = 18.0;
    public const MAX_OVERLOAD_HOURS = 6.0;
    public const MAX_PREPS = 4;
    public const DEAN_MAX_CONTACT_HOURS = 9.0;
    public const CHAIR_MAX_CONTACT_HOURS = 12.0;
    public const MIN_CONSULTATION_HOURS = 4.0;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function upsertPcInventory(int $applicationId, int $facultyRoomPcs, int $fteFacultyCount, int $adminHeadcount): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO facility_pc_inventory (application_id, faculty_room_pcs, fte_faculty_count, admin_headcount)
             VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                faculty_room_pcs = VALUES(faculty_room_pcs),
                fte_faculty_count = VALUES(fte_faculty_count),
                admin_headcount = VALUES(admin_headcount)'
        );
        $stmt->execute([
            $applicationId,
            max(0, $facultyRoomPcs),
            max(0, $fteFacultyCount),
            max(0, $adminHeadcount),
        ]);
    }

    /**
     * @return array{passed: bool, required_pcs: int, deficiencies: list<array{code: string, message: string}>}
     */
    public function evaluateLoadsAndInventory(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT f.faculty_id, f.faculty_code, f.employment_type, f.outside_teaching_permit_filed,
                    f.consultation_hrs_wk, f.consultation_days, f.admin_role,
                    SUM(a.units) AS total_units,
                    SUM(a.contact_hrs_wk) AS total_contact_hrs,
                    COUNT(DISTINCT a.prep_code) AS prep_count
             FROM faculty_assignments a
             JOIN faculty_members f ON f.faculty_id = a.faculty_id
             WHERE a.application_id = ?
             GROUP BY f.faculty_id'
        );
        $stmt->execute([$applicationId]);
        $rows = $stmt->fetchAll();

        $deficiencies = [];
        foreach ($rows as $r) {
            $code = (string) $r['faculty_code'];
            $units = (float) $r['total_units'];
            $hrs = (float) $r['total_contact_hrs'];
            $preps = (int) $r['prep_count'];
            $adminRole = (string) $r['admin_role'];
            $empType = (string) $r['employment_type'];
            $consultHrs = (float) $r['consultation_hrs_wk'];
            $consultDays = self::parseDays((string) $r['consultation_days']);

            if ($units > self::MAX_UNITS) {
                $deficiencies[] = ['code' => 'LOAD_UNITS_OVER_24', 'message' => "$code exceeds 24 units ($units u)."];
            }
            if ($hrs > self::MAX_CONTACT_HOURS) {
                $deficiencies[] = ['code' => 'LOAD_CONTACT_OVER_30H', 'message' => "$code exceeds 30 contact hrs/wk ($hrs h)."];
            }
            if ($preps > self::MAX_PREPS) {
                $deficiencies[] = ['code' => 'LOAD_PREPS_OVER_4', 'message' => "$code has $preps distinct preparations (max 4)."];
            }
            if ($empType === 'FT' && $adminRole === 'NONE' && ($hrs - self::STANDARD_FT_CONTACT_HOURS) > self::MAX_OVERLOAD_HOURS) {
                $deficiencies[] = ['code' => 'LOAD_OVERLOAD_OVER_6H', 'message' => "$code exceeds 6h overload limit ($hrs h total)."];
            }
            if ($adminRole === 'DEAN' && $hrs > self::DEAN_MAX_CONTACT_HOURS) {
                $deficiencies[] = ['code' => 'LOAD_DEAN_OVER_9H', 'message' => "Dean $code exceeds 9h teaching load ($hrs h)."];
            }
            if ($adminRole === 'CHAIR' && $hrs > self::CHAIR_MAX_CONTACT_HOURS) {
                $deficiencies[] = ['code' => 'LOAD_CHAIR_OVER_12H', 'message' => "Program Chair $code exceeds 12h teaching load ($hrs h)."];
            }
            if ($consultHrs < self::MIN_CONSULTATION_HOURS) {
                $deficiencies[] = ['code' => 'LOAD_CONSULTATION_UNDER_4H', 'message' => "$code has < 4h/wk consultation."];
            } elseif (self::isWeekendOnly($consultDays)) {
                $deficiencies[] = ['code' => 'LOAD_WEEKEND_CONSULTATION', 'message' => "$code consultation cannot be weekend-only."];
            }
            if ($empType === 'PT' && ((int) $r['outside_teaching_permit_filed']) !== 1) {
                $deficiencies[] = ['code' => 'LOAD_PT_OUTSIDE_PERMIT', 'message' => "Part-time $code lacks outside-teaching permit."];
            }
        }

        $pcStmt = $this->pdo->prepare('SELECT faculty_room_pcs, fte_faculty_count, admin_headcount FROM facility_pc_inventory WHERE application_id = ?');
        $pcStmt->execute([$applicationId]);
        $pc = $pcStmt->fetch();
        $requiredPcs = 0;
        if (is_array($pc)) {
            $requiredPcs = (int) ceil(((int) $pc['fte_faculty_count']) / 3.0) + (int) $pc['admin_headcount'];
            if ((int) $pc['faculty_room_pcs'] < $requiredPcs) {
                $deficiencies[] = [
                    'code' => 'FACILITY_PC_DEFICIT',
                    'message' => sprintf('Faculty room PCs (%d) below required 1:3 FTE + 1/admin (%d).', (int) $pc['faculty_room_pcs'], $requiredPcs),
                ];
            }
        }

        return [
            'passed' => $deficiencies === [],
            'required_pcs' => $requiredPcs,
            'deficiencies' => $deficiencies,
        ];
    }

    /**
     * @return list<string>
     */
    private static function parseDays(string $raw): array
    {
        $parts = array_map(static fn (string $s): string => strtoupper(trim($s)), explode(',', $raw));
        return array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
    }

    /**
     * @param list<string> $days
     */
    private static function isWeekendOnly(array $days): bool
    {
        if ($days === []) {
            return true;
        }
        $weekdays = ['MON', 'TUE', 'WED', 'THU', 'FRI'];
        foreach ($days as $d) {
            if (in_array($d, $weekdays, true)) {
                return false;
            }
        }
        return true;
    }
}
