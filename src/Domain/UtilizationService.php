<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class UtilizationService
{
    public const SEMESTER_WEEKS = 18.0;
    public const STANDARD_WEEKLY_ROOM_HOURS = 78.0; // 07:00-20:00 Mon-Sat

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array{
     *   passed: bool,
     *   deficiencies: list<array{course_id: int, course_code: string, required_hrs_wk: float, required_hrs_sem: float, scheduled_hrs_wk: float}>
     * }
     */
    public function auditContactHours(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT course_id, course_code, lec_units, lab_units, scheduled_contact_hours_wk
             FROM curriculum_courses
             WHERE application_id = ?
             ORDER BY year_level ASC, course_code ASC'
        );
        $stmt->execute([$applicationId]);
        $deficiencies = [];
        foreach ($stmt->fetchAll() as $row) {
            $lec = (float) $row['lec_units'];
            $lab = (float) $row['lab_units'];
            $reqWk = CurriculumService::requiredContactHoursPerWeek($lec, $lab);
            $schedWk = (float) $row['scheduled_contact_hours_wk'];
            if ($schedWk < $reqWk) {
                $deficiencies[] = [
                    'course_id' => (int) $row['course_id'],
                    'course_code' => (string) $row['course_code'],
                    'required_hrs_wk' => $reqWk,
                    'required_hrs_sem' => $reqWk * self::SEMESTER_WEEKS,
                    'scheduled_hrs_wk' => $schedWk,
                ];
            }
        }
        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
        ];
    }

    public function addRoom(string $roomCode, string $roomType, int $capacity): int
    {
        $code = strtoupper(trim($roomCode));
        $type = strtoupper(trim($roomType));
        if ($code === '' || !in_array($type, ['CLASSROOM', 'LAB'], true) || $capacity < 1) {
            throw new InvalidArgumentException('Valid room code, type (CLASSROOM/LAB), and capacity are required.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO campus_rooms (room_code, room_type, capacity)
             VALUES (?, ?, ?)
             ON DUPLICATE KEY UPDATE room_type = VALUES(room_type), capacity = VALUES(capacity)'
        );
        $stmt->execute([$code, $type, $capacity]);

        $idStmt = $this->pdo->prepare('SELECT room_id FROM campus_rooms WHERE room_code = ?');
        $idStmt->execute([$code]);
        return (int) $idStmt->fetchColumn();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRooms(): array
    {
        return $this->pdo->query('SELECT room_id, room_code, room_type, capacity FROM campus_rooms ORDER BY room_code ASC')->fetchAll();
    }

    public function addSchedule(
        int $applicationId,
        int $courseId,
        int $roomId,
        string $sectionCode,
        string $cohortType,
        int $sectionSize,
        string $dayOfWeek,
        string $startTime,
        string $endTime,
        string $signedBy
    ): int {
        $cohort = strtoupper(trim($cohortType));
        $day = strtoupper(trim($dayOfWeek));
        if (!in_array($cohort, ['EXISTING', 'INCOMING'], true)) {
            throw new InvalidArgumentException('Cohort type must be EXISTING or INCOMING.');
        }
        if (!in_array($day, ['MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'], true)) {
            throw new InvalidArgumentException('Invalid day of week.');
        }
        if (strtotime($endTime) <= strtotime($startTime)) {
            throw new InvalidArgumentException('End time must be after start time.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO room_schedules
             (application_id, course_id, room_id, section_code, cohort_type, section_size, day_of_week, start_time, end_time, signed_by)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $applicationId,
            $courseId,
            $roomId,
            strtoupper(trim($sectionCode)),
            $cohort,
            max(1, $sectionSize),
            $day,
            $startTime,
            $endTime,
            trim($signedBy),
        ]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listSchedules(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT rs.schedule_id, rs.application_id, rs.section_code, rs.cohort_type, rs.section_size,
                    rs.day_of_week, rs.start_time, rs.end_time, rs.signed_by,
                    cr.room_id, cr.room_code, cr.room_type, cr.capacity,
                    cc.course_id, cc.course_code, cc.course_title
             FROM room_schedules rs
             JOIN campus_rooms cr ON cr.room_id = rs.room_id
             JOIN curriculum_courses cc ON cc.course_id = rs.course_id
             WHERE rs.application_id = ?
             ORDER BY cr.room_code ASC, FIELD(rs.day_of_week, 'MON', 'TUE', 'WED', 'THU', 'FRI', 'SAT'), rs.start_time ASC"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{
     *   passed: bool,
     *   conflicts: list<array<string, mixed>>,
     *   capacity_overruns: list<array<string, mixed>>,
     *   rooms: list<array{room_code: string, room_type: string, capacity: int, scheduled_hrs_wk: float, utilization_pct: float}>
     * }
     */
    public function evaluateUtilization(int $applicationId): array
    {
        $schedules = $this->listSchedules($applicationId);
        $conflicts = [];
        $capacityOverruns = [];
        $roomHours = [];

        $count = count($schedules);
        for ($i = 0; $i < $count; $i++) {
            $a = $schedules[$i];
            $durHrs = (strtotime((string) $a['end_time']) - strtotime((string) $a['start_time'])) / 3600.0;
            $roomKey = (string) $a['room_code'];
            if (!isset($roomHours[$roomKey])) {
                $roomHours[$roomKey] = [
                    'room_code' => $roomKey,
                    'room_type' => (string) $a['room_type'],
                    'capacity' => (int) $a['capacity'],
                    'scheduled_hrs_wk' => 0.0,
                    'utilization_pct' => 0.0,
                ];
            }
            $roomHours[$roomKey]['scheduled_hrs_wk'] += $durHrs;

            if ((int) $a['section_size'] > (int) $a['capacity']) {
                $capacityOverruns[] = [
                    'room_code' => $roomKey,
                    'section_code' => (string) $a['section_code'],
                    'section_size' => (int) $a['section_size'],
                    'capacity' => (int) $a['capacity'],
                ];
            }

            for ($j = $i + 1; $j < $count; $j++) {
                $b = $schedules[$j];
                if ((int) $a['room_id'] === (int) $b['room_id']
                    && (string) $a['day_of_week'] === (string) $b['day_of_week']
                    && (string) $a['start_time'] < (string) $b['end_time']
                    && (string) $b['start_time'] < (string) $a['end_time']
                ) {
                    $conflicts[] = [
                        'room_code' => $roomKey,
                        'day_of_week' => (string) $a['day_of_week'],
                        'section_a' => (string) $a['section_code'],
                        'section_b' => (string) $b['section_code'],
                    ];
                }
            }
        }

        foreach ($roomHours as &$rh) {
            $rh['utilization_pct'] = round(($rh['scheduled_hrs_wk'] / self::STANDARD_WEEKLY_ROOM_HOURS) * 100.0, 2);
        }
        unset($rh);

        return [
            'passed' => $conflicts === [] && $capacityOverruns === [],
            'conflicts' => $conflicts,
            'capacity_overruns' => $capacityOverruns,
            'rooms' => array_values($roomHours),
        ];
    }

    public function exportCsv(int $applicationId): string
    {
        $rows = $this->listSchedules($applicationId);
        $fh = fopen('php://temp', 'r+');
        fputcsv($fh, ['Room Code', 'Room Type', 'Capacity', 'Day', 'Start', 'End', 'Section', 'Cohort', 'Size', 'Course Code', 'Course Title', 'Signed By']);
        foreach ($rows as $r) {
            fputcsv($fh, [
                $r['room_code'],
                $r['room_type'],
                $r['capacity'],
                $r['day_of_week'],
                $r['start_time'],
                $r['end_time'],
                $r['section_code'],
                $r['cohort_type'],
                $r['section_size'],
                $r['course_code'],
                $r['course_title'],
                $r['signed_by'],
            ]);
        }
        rewind($fh);
        $csv = (string) stream_get_contents($fh);
        fclose($fh);
        return $csv;
    }
}
