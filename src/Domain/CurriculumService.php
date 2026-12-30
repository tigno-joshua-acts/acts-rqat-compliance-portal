<?php

declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class CurriculumService
{
    public const CLUSTERS = [
        'GE_CORE',
        'GE_ELECTIVE',
        'GE_RIZAL',
        'PE_PATHFIT',
        'NSTP',
        'PEACE_IP',
        'PSG_CORE',
        'PSG_ELECTIVE',
        'ADDITIONAL_MATH',
        'DOMAIN_COURSE',
        'OJT_PRACTICUM',
        'THESIS_CAPSTONE',
        'INSTITUTIONAL',
    ];

    public const NSTP_COMPONENTS = ['CWTS', 'ROTC', 'LTS'];
    public const EMC_TRACKS = ['GD', 'DAT'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function requiredContactHoursPerWeek(float $lecUnits, float $labUnits): float
    {
        return ($lecUnits * 1.0) + ($labUnits * 3.0);
    }

    /**
     * @param array<string, mixed> $input
     */
    public function addCourse(int $applicationId, array $input, ?int $officerId = null): int
    {
        $yearLevel = (int) ($input['year_level'] ?? 1);
        $semester = strtoupper(trim((string) ($input['semester'] ?? '1')));
        $code = strtoupper(trim((string) ($input['course_code'] ?? '')));
        $title = trim((string) ($input['course_title'] ?? ''));
        $cluster = strtoupper(trim((string) ($input['course_cluster'] ?? '')));
        $lec = (float) ($input['lec_units'] ?? 0);
        $lab = (float) ($input['lab_units'] ?? 0);
        $total = (float) ($input['total_units'] ?? ($lec + $lab));
        $contact = (float) ($input['scheduled_contact_hours_wk'] ?? self::requiredContactHoursPerWeek($lec, $lab));
        $nstp = isset($input['nstp_component']) && trim((string) $input['nstp_component']) !== ''
            ? strtoupper(trim((string) $input['nstp_component']))
            : null;
        $track = isset($input['emc_track']) && trim((string) $input['emc_track']) !== ''
            ? strtoupper(trim((string) $input['emc_track']))
            : null;
        $prereqs = strtoupper(trim((string) ($input['prereq_codes'] ?? '')));
        $coreqs = strtoupper(trim((string) ($input['coreq_codes'] ?? '')));
        $isInst = ((int) ($input['is_institutional'] ?? ($cluster === 'INSTITUTIONAL' ? 1 : 0))) === 1 ? 1 : 0;

        if ($yearLevel < 1 || $yearLevel > 4 || !in_array($semester, ['1', '2', 'SUMMER'], true)) {
            throw new InvalidArgumentException('Invalid year level or semester.');
        }
        if ($code === '' || $title === '' || !in_array($cluster, self::CLUSTERS, true)) {
            throw new InvalidArgumentException('Valid course code, title, and cluster are required.');
        }
        if ($cluster === 'PE_PATHFIT' && ($lab > 0.0 || $lec >= 3.0)) {
            throw new InvalidArgumentException('PATHFIT cannot be encoded as Lab or 3u Lec.');
        }
        if ($nstp !== null && !in_array($nstp, self::NSTP_COMPONENTS, true)) {
            throw new InvalidArgumentException('Invalid NSTP component.');
        }
        if ($track !== null && !in_array($track, self::EMC_TRACKS, true)) {
            throw new InvalidArgumentException('Invalid BSEMC track.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO curriculum_courses
             (application_id, year_level, semester, course_code, course_title, course_cluster,
              lec_units, lab_units, total_units, scheduled_contact_hours_wk, nstp_component,
              emc_track, prereq_codes, coreq_codes, is_institutional, created_by_officer_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                year_level = VALUES(year_level),
                semester = VALUES(semester),
                course_title = VALUES(course_title),
                course_cluster = VALUES(course_cluster),
                lec_units = VALUES(lec_units),
                lab_units = VALUES(lab_units),
                total_units = VALUES(total_units),
                scheduled_contact_hours_wk = VALUES(scheduled_contact_hours_wk),
                nstp_component = VALUES(nstp_component),
                emc_track = VALUES(emc_track),
                prereq_codes = VALUES(prereq_codes),
                coreq_codes = VALUES(coreq_codes),
                is_institutional = VALUES(is_institutional)'
        );
        $stmt->execute([
            $applicationId,
            $yearLevel,
            $semester,
            $code,
            $title,
            $cluster,
            $lec,
            $lab,
            $total,
            $contact,
            $nstp,
            $track,
            $prereqs,
            $coreqs,
            $isInst,
            $officerId,
        ]);

        $idStmt = $this->pdo->prepare('SELECT course_id FROM curriculum_courses WHERE application_id = ? AND course_code = ?');
        $idStmt->execute([$applicationId, $code]);
        return (int) $idStmt->fetchColumn();
    }

    public function deleteCourse(int $applicationId, int $courseId): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM curriculum_courses WHERE application_id = ? AND course_id = ?');
        $stmt->execute([$applicationId, $courseId]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listCourses(int $applicationId): array
    {
        $stmt = $this->pdo->prepare(
            "SELECT course_id, application_id, year_level, semester, course_code, course_title, course_cluster,
                    lec_units, lab_units, total_units, scheduled_contact_hours_wk, nstp_component,
                    emc_track, prereq_codes, coreq_codes, is_institutional
             FROM curriculum_courses
             WHERE application_id = ?
             ORDER BY year_level ASC, FIELD(semester, '1', '2', 'SUMMER'), course_code ASC"
        );
        $stmt->execute([$applicationId]);
        return $stmt->fetchAll();
    }

    /**
     * @return array{
     *   program_code: string,
     *   passed: bool,
     *   totals: array<string, float>,
     *   deficiencies: list<array{code: string, severity: string, message: string}>
     * }
     */
    public function evaluateCurriculum(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT program_code FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $programCode = strtoupper((string) ($appStmt->fetchColumn() ?: ''));
        if ($programCode === '') {
            throw new InvalidArgumentException('Application not found.');
        }

        $courses = $this->listCourses($applicationId);
        $totals = [
            'ge_core' => 0.0,
            'ge_elective' => 0.0,
            'ge_rizal' => 0.0,
            'ge_total' => 0.0,
            'pe_total' => 0.0,
            'nstp_total' => 0.0,
            'peace_ip' => 0.0,
            'psg_core' => 0.0,
            'psg_elective' => 0.0,
            'additional_math_total' => 0.0,
            'domain_total' => 0.0,
            'ojt_total' => 0.0,
            'thesis_total' => 0.0,
            'ched_total' => 0.0,
            'institutional_total' => 0.0,
        ];

        $deficiencies = [];
        $nstpMissingComponent = false;
        $psgCoreCount = 0;
        $emcTracks = [];
        $termIndexByCode = [];
        $nonOjtChedUnits = 0.0;

        foreach ($courses as $c) {
            $units = (float) $c['total_units'];
            $cluster = (string) $c['course_cluster'];
            $isInst = ((int) $c['is_institutional']) === 1 || $cluster === 'INSTITUTIONAL';
            $termIndexByCode[(string) $c['course_code']] = self::termRank((int) $c['year_level'], (string) $c['semester']);

            if ($isInst) {
                $totals['institutional_total'] += $units;
                continue;
            }

            $totals['ched_total'] += $units;
            if ($cluster !== 'OJT_PRACTICUM') {
                $nonOjtChedUnits += $units;
            }

            match ($cluster) {
                'GE_CORE' => $totals['ge_core'] += $units,
                'GE_ELECTIVE' => $totals['ge_elective'] += $units,
                'GE_RIZAL' => $totals['ge_rizal'] += $units,
                'PE_PATHFIT' => $totals['pe_total'] += $units,
                'NSTP' => $totals['nstp_total'] += $units,
                'PEACE_IP' => $totals['peace_ip'] += $units,
                'PSG_CORE' => $totals['psg_core'] += $units,
                'PSG_ELECTIVE' => $totals['psg_elective'] += $units,
                'ADDITIONAL_MATH' => $totals['additional_math_total'] += $units,
                'DOMAIN_COURSE' => $totals['domain_total'] += $units,
                'OJT_PRACTICUM' => $totals['ojt_total'] += $units,
                'THESIS_CAPSTONE' => $totals['thesis_total'] += $units,
                default => null,
            };

            if ($cluster === 'PSG_CORE') {
                $psgCoreCount++;
            }
            if ($cluster === 'NSTP' && trim((string) ($c['nstp_component'] ?? '')) === '') {
                $nstpMissingComponent = true;
            }
            if (!empty($c['emc_track'])) {
                $emcTracks[(string) $c['emc_track']] = true;
            }
        }

        $totals['ge_total'] = $totals['ge_core'] + $totals['ge_elective'] + $totals['ge_rizal'];

        if ($totals['ge_core'] < 24.0 || $totals['ge_elective'] < 9.0 || $totals['ge_rizal'] < 3.0 || $totals['ge_total'] < 36.0) {
            $deficiencies[] = [
                'code' => 'CURR_NEW_GE',
                'severity' => 'CMO_DEFICIENCY',
                'message' => 'New GE must be 36u (24u Core + 9u Electives + 3u Rizal).',
            ];
        }
        if ($totals['pe_total'] < 8.0) {
            $deficiencies[] = [
                'code' => 'CURR_PATHFIT',
                'severity' => 'CMO_DEFICIENCY',
                'message' => 'PATHFIT must total 8u (4 courses x 2u Lec).',
            ];
        }
        if ($totals['nstp_total'] < 6.0 || $nstpMissingComponent) {
            $deficiencies[] = [
                'code' => 'CURR_NSTP',
                'severity' => 'CMO_DEFICIENCY',
                'message' => 'NSTP must total 6u with specified component (CWTS/ROTC/LTS).',
            ];
        }
        if ($totals['peace_ip'] <= 0.0) {
            $deficiencies[] = [
                'code' => 'CURR_PEACE_IP',
                'severity' => 'CMO_DEFICIENCY',
                'message' => 'Peace / Indigenous Peoples Studies course is required.',
            ];
        }

        // Program-specific PSG checks
        if ($programCode === 'BSCS') {
            if ($totals['additional_math_total'] < 3.0) {
                $deficiencies[] = ['code' => 'CURR_BSCS_MATH', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSCS requires at least 3.0u Additional Math.'];
            }
            if ($totals['psg_elective'] < 9.0) {
                $deficiencies[] = ['code' => 'CURR_BSCS_ELECTIVES', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSCS requires at least 9.0u algorithm/theory electives.'];
            }
        } elseif ($programCode === 'BSIS') {
            if ($totals['psg_elective'] < 12.0) {
                $deficiencies[] = ['code' => 'CURR_BSIS_ELECTIVES', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSIS requires at least 12.0u IS professional electives.'];
            }
            if ($totals['domain_total'] <= 0.0) {
                $deficiencies[] = ['code' => 'CURR_BSIS_DOMAIN', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSIS requires business domain courses.'];
            }
        } elseif ($programCode === 'BSEMC') {
            if ($emcTracks === []) {
                $deficiencies[] = ['code' => 'CURR_BSEMC_TRACK', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSEMC requires explicit GD or DAT track declaration.'];
            }
            if ($psgCoreCount < 5) {
                $deficiencies[] = ['code' => 'CURR_BSEMC_CORE', 'severity' => 'CMO_DEFICIENCY', 'message' => 'BSEMC requires 5 core EMC courses.'];
            }
        }

        // OJT/Capstone prerequisite completion threshold (70% BSCS/BSIS, 80% BSEMC)
        $ojtRatioThreshold = $programCode === 'BSEMC' ? 0.80 : 0.70;
        foreach ($courses as $c) {
            if ((string) $c['course_cluster'] !== 'OJT_PRACTICUM') {
                continue;
            }
            $ojtRank = self::termRank((int) $c['year_level'], (string) $c['semester']);
            $priorUnits = 0.0;
            foreach ($courses as $other) {
                if ((int) $other['is_institutional'] === 1 || (string) $other['course_cluster'] === 'OJT_PRACTICUM') {
                    continue;
                }
                if (self::termRank((int) $other['year_level'], (string) $other['semester']) < $ojtRank) {
                    $priorUnits += (float) $other['total_units'];
                }
            }
            $ratio = $nonOjtChedUnits > 0.0 ? ($priorUnits / $nonOjtChedUnits) : 0.0;
            if ($ratio < $ojtRatioThreshold) {
                $deficiencies[] = [
                    'code' => 'CURR_OJT_THRESHOLD',
                    'severity' => 'CMO_DEFICIENCY',
                    'message' => sprintf('OJT requires %.0f%% curriculum completion prior to enrollment.', $ojtRatioThreshold * 100),
                ];
            }
        }

        // Prerequisite and corequisite chain validation
        foreach ($courses as $c) {
            $myRank = self::termRank((int) $c['year_level'], (string) $c['semester']);
            foreach (self::parseCodeList((string) $c['prereq_codes']) as $pre) {
                if (!isset($termIndexByCode[$pre]) || $termIndexByCode[$pre] >= $myRank) {
                    $deficiencies[] = [
                        'code' => 'CURR_PREREQ_CHAIN',
                        'severity' => 'CMO_DEFICIENCY',
                        'message' => sprintf('Course %s has missing or out-of-order prerequisite %s.', $c['course_code'], $pre),
                    ];
                }
            }
            foreach (self::parseCodeList((string) $c['coreq_codes']) as $co) {
                if (!isset($termIndexByCode[$co]) || $termIndexByCode[$co] > $myRank) {
                    $deficiencies[] = [
                        'code' => 'CURR_COREQ_CHAIN',
                        'severity' => 'CMO_DEFICIENCY',
                        'message' => sprintf('Course %s has missing or out-of-order corequisite %s.', $c['course_code'], $co),
                    ];
                }
            }
        }

        return [
            'program_code' => $programCode,
            'passed' => $deficiencies === [],
            'totals' => $totals,
            'deficiencies' => $deficiencies,
        ];
    }

    private static function termRank(int $year, string $semester): int
    {
        $semOffset = match ($semester) {
            '1' => 1,
            '2' => 2,
            default => 3,
        };
        return ($year * 10) + $semOffset;
    }

    /**
     * @return list<string>
     */
    private static function parseCodeList(string $raw): array
    {
        if (trim($raw) === '') {
            return [];
        }
        $parts = array_map(static fn (string $s): string => strtoupper(trim($s)), explode(',', $raw));
        return array_values(array_filter($parts, static fn (string $s): bool => $s !== ''));
    }
}
