<?php

declare(strict_types=1);

namespace App\Domain;

use PDO;

final class LibraryLabCalculatorService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertLibrary(int $applicationId, array $input): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO library_assessments
             (application_id, student_population, titles_count, filipiniana_titles, last_5yr_titles,
              prof_courses_count, books_per_prof_course_min, journals_count, periodicals_count,
              seating_capacity, ft_librarians, ft_library_staff, e_db_active, collection_policy_5pt, consortia_moa_notarized)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                student_population = VALUES(student_population),
                titles_count = VALUES(titles_count),
                filipiniana_titles = VALUES(filipiniana_titles),
                last_5yr_titles = VALUES(last_5yr_titles),
                prof_courses_count = VALUES(prof_courses_count),
                books_per_prof_course_min = VALUES(books_per_prof_course_min),
                journals_count = VALUES(journals_count),
                periodicals_count = VALUES(periodicals_count),
                seating_capacity = VALUES(seating_capacity),
                ft_librarians = VALUES(ft_librarians),
                ft_library_staff = VALUES(ft_library_staff),
                e_db_active = VALUES(e_db_active),
                collection_policy_5pt = VALUES(collection_policy_5pt),
                consortia_moa_notarized = VALUES(consortia_moa_notarized)'
        );
        $stmt->execute([
            $applicationId,
            max(0, (int) ($input['student_population'] ?? 0)),
            max(0, (int) ($input['titles_count'] ?? 0)),
            max(0, (int) ($input['filipiniana_titles'] ?? 0)),
            max(0, (int) ($input['last_5yr_titles'] ?? 0)),
            max(0, (int) ($input['prof_courses_count'] ?? 0)),
            max(0, (int) ($input['books_per_prof_course_min'] ?? 0)),
            max(0, (int) ($input['journals_count'] ?? 0)),
            max(0, (int) ($input['periodicals_count'] ?? 0)),
            max(0, (int) ($input['seating_capacity'] ?? 0)),
            max(0, (int) ($input['ft_librarians'] ?? 0)),
            max(0, (int) ($input['ft_library_staff'] ?? 0)),
            !empty($input['e_db_active']) ? 1 : 0,
            !empty($input['collection_policy_5pt']) ? 1 : 0,
            !empty($input['consortia_moa_notarized']) ? 1 : 0,
        ]);
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, message: string}>, advisories: list<array{code: string, message: string}>}
     */
    public function evaluateLibrary(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT stage FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $stage = strtoupper((string) ($appStmt->fetchColumn() ?: 'GP'));

        $stmt = $this->pdo->prepare('SELECT * FROM library_assessments WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return [
                'passed' => false,
                'deficiencies' => [['code' => 'LIB_MISSING', 'message' => 'Library assessment not yet encoded.']],
                'advisories' => [],
            ];
        }

        $pop = (int) $row['student_population'];
        $titles = (int) $row['titles_count'];
        $fil = (int) $row['filipiniana_titles'];
        $curr5 = (int) $row['last_5yr_titles'];
        $booksPerCourse = (int) $row['books_per_prof_course_min'];
        $journals = (int) $row['journals_count'];
        $periodicals = (int) $row['periodicals_count'];
        $seating = (int) $row['seating_capacity'];
        $librarians = (int) $row['ft_librarians'];
        $staff = (int) $row['ft_library_staff'];

        $minTitles = $stage === 'GR' ? 5000 : 3000;
        $deficiencies = [];
        $advisories = [];

        if ($titles < $minTitles) {
            $deficiencies[] = ['code' => 'LIB_TITLES_MIN', 'message' => "Unique titles ($titles) below $stage floor ($minTitles)."];
        }
        if ($titles === 0 || ($fil / $titles) < 0.10) {
            $deficiencies[] = ['code' => 'LIB_FILIPINIANA_10PCT', 'message' => 'Filipiniana holdings must be >= 10% of total titles.'];
        }
        if ($titles === 0 || ($curr5 / $titles) < 0.20) {
            $deficiencies[] = ['code' => 'LIB_CURRENCY_20PCT', 'message' => 'Titles published in the last 5 years must be >= 20%.'];
        }
        if ($booksPerCourse < 5) {
            $deficiencies[] = ['code' => 'LIB_BOOKS_PER_COURSE', 'message' => 'Requires >= 5 distinct book titles per professional course.'];
        }
        if ($journals < 3 || $periodicals < 50) {
            $deficiencies[] = ['code' => 'LIB_JOURNALS_PERIODICALS', 'message' => 'Requires >= 3 professional journals and >= 50 periodicals.'];
        }

        $minSeating5 = (int) ceil($pop * 0.05);
        $targetSeating15 = (int) ceil($pop * 0.15);
        if ($pop > 0 && $seating < $minSeating5) {
            $deficiencies[] = ['code' => 'LIB_SEATING_5PCT', 'message' => "Seating ($seating) below 5% statutory floor ($minSeating5)."];
        } elseif ($pop > 0 && $seating < $targetSeating15) {
            $advisories[] = ['code' => 'LIB_SEATING_15PCT_QA', 'message' => "QA Advisory: seating ($seating) below 15% institutional target ($targetSeating15)."];
        }

        $extraTiers = $pop > 1000 ? (int) ceil(($pop - 1000) / 3000.0) : 0;
        $reqLibrarians = 1 + $extraTiers;
        $reqStaff = 1 + ($extraTiers * 3);
        if ($librarians < $reqLibrarians || $staff < $reqStaff) {
            $deficiencies[] = [
                'code' => 'LIB_STAFFING_TIER',
                'message' => "Staffing ($librarians librarians, $staff staff) below tier requirement ($reqLibrarians librarians, $reqStaff staff).",
            ];
        }

        if (((int) $row['e_db_active']) !== 1 || ((int) $row['collection_policy_5pt']) !== 1 || ((int) $row['consortia_moa_notarized']) !== 1) {
            $deficiencies[] = ['code' => 'LIB_EDB_POLICY_MOA', 'message' => 'Active e-database, 5-point Collection Policy, and notarized Consortia MOA are required.'];
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
            'advisories' => $advisories,
        ];
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertLab(int $applicationId, array $input): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO lab_assessments
             (application_id, student_population, total_workstations, largest_lab_class_size, lab_room_workstations,
              bandwidth_mbps, bsemc_gpu_compliant, gpu_po_signed, gpu_delivery_scheduled, gpu_undertaking_notarized, gpu_physically_commissioned)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE
                student_population = VALUES(student_population),
                total_workstations = VALUES(total_workstations),
                largest_lab_class_size = VALUES(largest_lab_class_size),
                lab_room_workstations = VALUES(lab_room_workstations),
                bandwidth_mbps = VALUES(bandwidth_mbps),
                bsemc_gpu_compliant = VALUES(bsemc_gpu_compliant),
                gpu_po_signed = VALUES(gpu_po_signed),
                gpu_delivery_scheduled = VALUES(gpu_delivery_scheduled),
                gpu_undertaking_notarized = VALUES(gpu_undertaking_notarized),
                gpu_physically_commissioned = VALUES(gpu_physically_commissioned)'
        );
        $stmt->execute([
            $applicationId,
            max(0, (int) ($input['student_population'] ?? 0)),
            max(0, (int) ($input['total_workstations'] ?? 0)),
            max(0, (int) ($input['largest_lab_class_size'] ?? 0)),
            max(0, (int) ($input['lab_room_workstations'] ?? 0)),
            (float) ($input['bandwidth_mbps'] ?? 0.0),
            !empty($input['bsemc_gpu_compliant']) ? 1 : 0,
            !empty($input['gpu_po_signed']) ? 1 : 0,
            !empty($input['gpu_delivery_scheduled']) ? 1 : 0,
            !empty($input['gpu_undertaking_notarized']) ? 1 : 0,
            !empty($input['gpu_physically_commissioned']) ? 1 : 0,
        ]);
    }

    /**
     * @return array{passed: bool, deficiencies: list<array{code: string, message: string}>, advisories: list<array{code: string, message: string}>}
     */
    public function evaluateLab(int $applicationId): array
    {
        $appStmt = $this->pdo->prepare('SELECT program_code, stage FROM applications WHERE application_id = ?');
        $appStmt->execute([$applicationId]);
        $app = $appStmt->fetch();
        $programCode = strtoupper((string) ($app['program_code'] ?? ''));
        $stage = strtoupper((string) ($app['stage'] ?? 'GP'));

        $stmt = $this->pdo->prepare('SELECT * FROM lab_assessments WHERE application_id = ?');
        $stmt->execute([$applicationId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return [
                'passed' => false,
                'deficiencies' => [['code' => 'LAB_MISSING', 'message' => 'Laboratory assessment not yet encoded.']],
                'advisories' => [],
            ];
        }

        $pop = (int) $row['student_population'];
        $totalWs = (int) $row['total_workstations'];
        $classSize = (int) $row['largest_lab_class_size'];
        $roomWs = (int) $row['lab_room_workstations'];
        $mbps = (float) $row['bandwidth_mbps'];

        $deficiencies = [];
        $advisories = [];

        $minWs = (int) ceil($pop / 5.0);
        if ($pop > 0 && $totalWs < $minWs) {
            $deficiencies[] = ['code' => 'LAB_WORKSTATION_1_5', 'message' => "Total workstations ($totalWs) below 1:5 population floor ($minWs)."];
        }
        if ($classSize > 0 && $roomWs < $classSize) {
            $deficiencies[] = ['code' => 'LAB_CLASS_1_1', 'message' => "Lab room workstations ($roomWs) below 1:1 class ratio ($classSize)."];
        }

        $minMbps = 4.0 * max(1, (int) ceil($pop / 500.0));
        if ($mbps < $minMbps) {
            $deficiencies[] = ['code' => 'LAB_BANDWIDTH_FLOOR', 'message' => "Bandwidth ($mbps Mbps) below 4 Mbps/500 students floor ($minMbps Mbps)."];
        } elseif ($mbps < 50.0) {
            $advisories[] = ['code' => 'LAB_BANDWIDTH_50MBPS_QA', 'message' => "QA Advisory: bandwidth ($mbps Mbps) below 50 Mbps institutional target."];
        }

        if ($programCode === 'BSEMC') {
            $gpProcurementOk = ((int) $row['gpu_po_signed']) === 1
                && ((int) $row['gpu_delivery_scheduled']) === 1
                && ((int) $row['gpu_undertaking_notarized']) === 1;
            $commissioned = ((int) $row['gpu_physically_commissioned']) === 1;
            if ($stage === 'GP') {
                if (!$commissioned && !$gpProcurementOk) {
                    $deficiencies[] = ['code' => 'LAB_BSEMC_GPU_GP', 'message' => 'BSEMC GP requires commissioned GPU lab or signed PO + delivery schedule + Notarized Undertaking.'];
                }
            } elseif (!$commissioned) {
                $deficiencies[] = ['code' => 'LAB_BSEMC_GPU_COMMISSIONING', 'message' => 'BSEMC GR/Renewal requires physically commissioned GPU workstations.'];
            }
        }

        return [
            'passed' => $deficiencies === [],
            'deficiencies' => $deficiencies,
            'advisories' => $advisories,
        ];
    }
}
