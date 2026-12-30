<?php
declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class ApplicationIntakeService
{
    public const FEE_APPLICATION_PHP = 8000.00;
    public const FEE_INSPECTION_PSG_PHP = 15000.00;
    public const FEE_INSPECTION_NON_PSG_PHP = 30000.00;
    public const FEE_SCHOOL_BOND_PHP = 100000.00;

    public function __construct(
        private readonly PDO $pdo,
        private readonly string $psgCatalogPath = 'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json'
    ) {
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public function loadPsgCatalog(): array
    {
        $raw = file_get_contents($this->psgCatalogPath);
        if ($raw === false) {
            return [];
        }
        $decoded = json_decode($raw, true);
        return is_array($decoded['programs'] ?? null) ? $decoded['programs'] : [];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{application_id: int, warnings: list<string>}
     */
    public function createApplication(int $institutionId, array $input, int $createdByOfficerId): array
    {
        $programCode = strtoupper(trim((string) ($input['program_code'] ?? '')));
        $programTitle = trim((string) ($input['program_title'] ?? ''));
        $cmoBasis = trim((string) ($input['cmo_basis'] ?? ''));
        $instituteId = (int) ($input['institute_id'] ?? 0);
        $stage = strtoupper(trim((string) ($input['stage'] ?? 'GP')));
        $modality = strtoupper(trim((string) ($input['modality'] ?? 'ONSITE')));
        $onlineRatio = (int) ($input['online_ratio'] ?? 0);
        $labOnsite = (bool) ($input['lab_shop_ojt_onsite'] ?? true);
        $hasResidentialGr = (bool) ($input['has_existing_residential_gr_or_copc'] ?? false);
        $chedroNoticeDate = $this->nullableDate($input['chedro_notice_date'] ?? null);
        $targetOpeningDate = $this->nullableDate($input['target_opening_date'] ?? null);
        $leadAppId = isset($input['lead_application_id']) && (int) $input['lead_application_id'] > 0
            ? (int) $input['lead_application_id']
            : null;
        $isNonPsg = (bool) ($input['is_non_psg'] ?? false);

        $catalog = $this->loadPsgCatalog();
        if (isset($catalog[$programCode])) {
            if ($programTitle === '') {
                $programTitle = (string) $catalog[$programCode]['title'];
            }
            if ($cmoBasis === '') {
                $cmoBasis = (string) $catalog[$programCode]['cmo'];
            }
        }
        if ($programCode === '' || $programTitle === '' || $instituteId <= 0) {
            throw new InvalidArgumentException('Program code, title, and institute are required.', 422);
        }
        if (!in_array($stage, ['GP', 'PRE_ISSUANCE', 'RENEWAL', 'GR'], true)) {
            throw new InvalidArgumentException('Invalid application stage.', 422);
        }
        if (!in_array($modality, ['ONSITE', 'BLENDED', 'ODEL'], true)) {
            throw new InvalidArgumentException('Invalid delivery modality.', 422);
        }

        $warnings = [];
        if ($modality === 'ONSITE') {
            if ($onlineRatio !== 0) {
                throw new InvalidArgumentException('ONSITE modality must have 0% online delivery ratio.', 422);
            }
        } elseif ($modality === 'BLENDED') {
            if ($onlineRatio < 1 || $onlineRatio > 50) {
                throw new InvalidArgumentException('BLENDED modality requires 1% to 50% online delivery (CMO No. 04, s. 2023).', 422);
            }
            if (!$labOnsite) {
                throw new InvalidArgumentException('BLENDED modality requires Lab/Shop/OJT courses to remain onsite.', 422);
            }
            if ($chedroNoticeDate === null || $targetOpeningDate === null) {
                $warnings[] = 'CMO_DEFICIENCY: CHEDRO written modality notice and target opening date required.';
            } else {
                $noticeTs = strtotime($chedroNoticeDate . ' UTC');
                $openTs = strtotime($targetOpeningDate . ' UTC');
                if ($noticeTs === false || $openTs === false || ($openTs - $noticeTs) < (30 * 86400)) {
                    $warnings[] = 'CMO_DEFICIENCY: Written CHEDRO modality notice must be filed at least 1 month before class opening.';
                }
            }
        } elseif ($modality === 'ODEL') {
            if ($onlineRatio < 51 || $onlineRatio > 100) {
                throw new InvalidArgumentException('ODEL modality requires >= 51% online delivery (CMO No. 12, s. 2025).', 422);
            }
            if ($stage === 'GP' && !$hasResidentialGr) {
                throw new InvalidArgumentException(
                    'STATUTORY_BLOCKER: Startup GP applications cannot use ODEL (>= 51% online) without an existing residential GR or COPC (CMO No. 12, s. 2025).',
                    422
                );
            }
        }

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO applications (
                    institution_id, institute_id, program_code, program_title, cmo_basis, stage,
                    modality, online_ratio, lab_shop_ojt_onsite, has_existing_residential_gr_or_copc,
                    chedro_notice_date, target_opening_date, lead_application_id, status, created_by_officer_id
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $ins->execute([
                $institutionId,
                $instituteId,
                $programCode,
                $programTitle,
                $cmoBasis !== '' ? $cmoBasis : 'Custom / Non-PSG',
                $stage,
                $modality,
                $onlineRatio,
                $labOnsite ? 1 : 0,
                $hasResidentialGr ? 1 : 0,
                $chedroNoticeDate,
                $targetOpeningDate,
                $leadAppId,
                'GATE_HOLD',
                $createdByOfficerId,
            ]);
            $appId = (int) $this->pdo->lastInsertId();

            $inspFee = $isNonPsg ? self::FEE_INSPECTION_NON_PSG_PHP : self::FEE_INSPECTION_PSG_PHP;
            $feeStmt = $this->pdo->prepare(
                'INSERT INTO application_payments_bonds (application_id, fee_type, amount_php, hard_deadline, verified)
                 VALUES (?, ?, ?, ?, 0)'
            );
            $deadline = $this->nullableDate($input['hard_deadline'] ?? null);
            $feeStmt->execute([$appId, 'APPLICATION_FEE', self::FEE_APPLICATION_PHP, $deadline]);
            $feeStmt->execute([$appId, 'INSPECTION_FEE', $inspFee, $deadline]);
            $feeStmt->execute([$appId, 'SCHOOL_BOND', self::FEE_SCHOOL_BOND_PHP, $deadline]);

            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        return ['application_id' => $appId, 'warnings' => $warnings];
    }

    public function recordPaymentVerification(
        int $applicationId,
        string $feeType,
        string $orNumber,
        string $chedroConfirmationRef,
        ?string $paidDate,
        bool $verified
    ): void {
        if (!in_array($feeType, ['APPLICATION_FEE', 'INSPECTION_FEE', 'SCHOOL_BOND'], true)) {
            throw new InvalidArgumentException('Invalid fee type.', 422);
        }
        $or = trim($orNumber);
        $bondRef = trim($chedroConfirmationRef);
        if ($verified && $or === '' && $bondRef === '') {
            throw new InvalidArgumentException('Official Receipt or CHEDRO confirmation reference is required to verify payment/bond.', 422);
        }
        $stmt = $this->pdo->prepare(
            'UPDATE application_payments_bonds
             SET or_number = ?, chedro_confirmation_ref = ?, paid_date = ?, verified = ?
             WHERE application_id = ? AND fee_type = ?'
        );
        $stmt->execute([
            $or,
            $bondRef,
            $this->nullableDate($paidDate),
            $verified ? 1 : 0,
            $applicationId,
            $feeType,
        ]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listApplicationsWithPayments(?string $todayDate = null): array
    {
        $today = $todayDate ?? gmdate('Y-m-d');
        $apps = $this->pdo->query(
            'SELECT a.*, i.code AS institute_code, lead.program_code AS lead_program_code
             FROM applications a
             INNER JOIN institutes i ON i.institute_id = a.institute_id
             LEFT JOIN applications lead ON lead.application_id = a.lead_application_id
             ORDER BY a.application_id'
        )->fetchAll();

        $payRows = $this->pdo->query('SELECT * FROM application_payments_bonds ORDER BY payment_id')->fetchAll();
        $payByApp = [];
        foreach ($payRows as $p) {
            $payByApp[(int) $p['application_id']][] = $p;
        }

        foreach ($apps as &$app) {
            $aid = (int) $app['application_id'];
            $items = $payByApp[$aid] ?? [];
            $allVerified = count($items) === 3;
            $overdueCount = 0;
            foreach ($items as $item) {
                if ((int) $item['verified'] !== 1) {
                    $allVerified = false;
                    $dl = $item['hard_deadline'] !== null ? (string) $item['hard_deadline'] : '';
                    if ($dl !== '' && $dl < $today) {
                        $overdueCount++;
                    }
                }
            }
            $app['payments'] = $items;
            $app['gate4_payment_hold'] = !$allVerified;
            $app['overdue_payment_count'] = $overdueCount;
        }
        return $apps;
    }

    private function nullableDate(mixed $val): ?string
    {
        if (!is_string($val)) {
            return null;
        }
        $trimmed = trim($val);
        return $trimmed === '' ? null : $trimmed;
    }
}
