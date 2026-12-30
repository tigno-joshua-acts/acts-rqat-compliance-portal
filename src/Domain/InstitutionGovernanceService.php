<?php
declare(strict_types=1);

namespace App\Domain;

use InvalidArgumentException;
use PDO;

final class InstitutionGovernanceService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return array<string, mixed>
     */
    public function getProfile(): array
    {
        $row = $this->pdo->query('SELECT * FROM institution_profile ORDER BY institution_id LIMIT 1')->fetch();
        if (!is_array($row)) {
            throw new InvalidArgumentException('Institution profile has not been initialized.');
        }
        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPermits(int $institutionId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM statutory_permits WHERE institution_id = ? ORDER BY permit_id');
        $stmt->execute([$institutionId]);
        return $stmt->fetchAll();
    }

    public function updateProfile(
        int $institutionId,
        string $secRegNo,
        bool $secPurposeVerified,
        string $campusTenureType,
        ?string $leaseExpiry,
        string $educationalOccupancyCertNo,
        string $authorizedPresidentSignatory,
        string $boardSecCertRef
    ): void {
        if (!in_array($campusTenureType, ['TCT', 'LEASE_5YR'], true)) {
            throw new InvalidArgumentException('Invalid campus tenure type.');
        }
        $stmt = $this->pdo->prepare(
            'UPDATE institution_profile
             SET sec_reg_no = ?, sec_purpose_verified = ?, campus_tenure_type = ?, lease_expiry = ?,
                 educational_occupancy_cert_no = ?, authorized_president_signatory = ?, board_sec_cert_ref = ?
             WHERE institution_id = ?'
        );
        $stmt->execute([
            trim($secRegNo),
            $secPurposeVerified ? 1 : 0,
            $campusTenureType,
            $leaseExpiry !== null && trim($leaseExpiry) !== '' ? trim($leaseExpiry) : null,
            trim($educationalOccupancyCertNo),
            trim($authorizedPresidentSignatory),
            trim($boardSecCertRef),
            $institutionId,
        ]);
    }

    public function upsertPermit(
        int $institutionId,
        string $permitType,
        string $referenceNo,
        bool $isProvisional,
        ?string $issuedDate,
        ?string $expiryDate,
        string $notes,
        ?string $todayDate = null
    ): string {
        $allowed = ['SEC', 'TCT_OR_LEASE', 'LGU_EDUC_OCCUPANCY', 'FSIC', 'SANITARY'];
        if (!in_array($permitType, $allowed, true)) {
            throw new InvalidArgumentException('Invalid permit type.');
        }

        $today = $todayDate ?? gmdate('Y-m-d');
        $profile = $this->getProfile();
        $ref = trim($referenceNo);
        $exp = ($expiryDate !== null && trim($expiryDate) !== '') ? trim($expiryDate) : null;
        $iss = ($issuedDate !== null && trim($issuedDate) !== '') ? trim($issuedDate) : null;

        $isBlocker = $ref === '' || $isProvisional;
        if ($exp !== null && $exp < $today) {
            $isBlocker = true;
        }
        if ($permitType === 'SEC' && (int) $profile['sec_purpose_verified'] !== 1) {
            $isBlocker = true;
        }
        if ($permitType === 'TCT_OR_LEASE' && (string) $profile['campus_tenure_type'] === 'LEASE_5YR') {
            $leaseExp = $profile['lease_expiry'] !== null ? (string) $profile['lease_expiry'] : '';
            if ($leaseExp === '' || $leaseExp < $today) {
                $isBlocker = true;
            }
        }
        if ($permitType === 'LGU_EDUC_OCCUPANCY' && $isProvisional) {
            $isBlocker = true;
        }

        $status = $isBlocker ? 'STATUTORY_BLOCKER' : 'VERIFIED';
        $stmt = $this->pdo->prepare(
            'INSERT INTO statutory_permits (institution_id, permit_type, reference_no, is_provisional, issued_date, expiry_date, status, notes)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE reference_no = VALUES(reference_no), is_provisional = VALUES(is_provisional),
                 issued_date = VALUES(issued_date), expiry_date = VALUES(expiry_date), status = VALUES(status), notes = VALUES(notes)'
        );
        $stmt->execute([$institutionId, $permitType, $ref, $isProvisional ? 1 : 0, $iss, $exp, $status, trim($notes)]);
        return $status;
    }

    /**
     * @return array{ready: bool, blockers: list<array{code: string, message: string}>}
     */
    public function evaluateReadiness(?string $todayDate = null): array
    {
        $today = $todayDate ?? gmdate('Y-m-d');
        $profile = $this->getProfile();
        $permits = $this->listPermits((int) $profile['institution_id']);
        $blockers = [];

        if ((int) $profile['sec_purpose_verified'] !== 1 || trim((string) $profile['sec_reg_no']) === '') {
            $blockers[] = ['code' => 'SB-01', 'message' => 'SEC registration or tertiary education primary purpose not verified.'];
        }
        if ((string) $profile['campus_tenure_type'] === 'LEASE_5YR') {
            $leaseExp = (string) ($profile['lease_expiry'] ?? '');
            if ($leaseExp === '' || $leaseExp < $today) {
                $blockers[] = ['code' => 'SB-02', 'message' => '5-year registered lease is missing or expired.'];
            }
        }
        if (trim((string) $profile['authorized_president_signatory']) === '' || trim((string) $profile['board_sec_cert_ref']) === '') {
            $blockers[] = ['code' => 'SIGNATORY-MISSING', 'message' => 'Single BOT-certified President signatory is required.'];
        }

        foreach ($permits as $p) {
            $pType = (string) $p['permit_type'];
            $isProv = (int) $p['is_provisional'] === 1;
            $exp = $p['expiry_date'] !== null ? (string) $p['expiry_date'] : '';
            if ((string) $p['status'] === 'STATUTORY_BLOCKER' || $isProv || ($exp !== '' && $exp < $today)) {
                $code = match ($pType) {
                    'SEC' => 'SB-01',
                    'TCT_OR_LEASE' => 'SB-02',
                    'LGU_EDUC_OCCUPANCY' => 'SB-03',
                    default => 'PERMIT-' . $pType,
                };
                $msg = $isProv
                    ? $pType . ' cannot use a provisional letter.'
                    : $pType . ' is missing, expired, or unverified.';
                $blockers[] = ['code' => $code, 'message' => $msg];
            }
        }

        return [
            'ready' => $blockers === [],
            'blockers' => $blockers,
        ];
    }
}
