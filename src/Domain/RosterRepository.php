<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;

final class RosterRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function pdo(): PDO
    {
        return $this->pdo;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listInstitutes(): array
    {
        return $this->pdo->query('SELECT institute_id, code, name FROM institutes ORDER BY code')->fetchAll();
    }

    public static function formatFormalName(array $officer): string
    {
        $first = trim((string) ($officer['first_name'] ?? ''));
        $last = trim((string) ($officer['last_name'] ?? ''));
        if ($first === '' && $last === '') {
            return trim((string) ($officer['full_name'] ?? ''));
        }
        $parts = array_values(array_filter([
            trim((string) ($officer['honorific'] ?? '')),
            $first,
            trim((string) ($officer['middle_name'] ?? '')),
            $last,
        ], static fn (string $v): bool => $v !== ''));
        $name = strtoupper(implode(' ', $parts));
        $creds = trim((string) ($officer['credentials'] ?? ''));
        return $creds !== '' ? $name . ', ' . $creds : $name;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOfficersWithRoles(): array
    {
        $sql = 'SELECT o.officer_id, o.full_name, o.first_name, o.middle_name, o.last_name,
                       o.honorific, o.credentials, o.institutional_title, o.committee_designation,
                       o.dual_hat_conflict_keys, o.is_active,
                       i.code AS institute_code, c.login_id, c.is_enabled AS credential_enabled
                FROM officers o
                LEFT JOIN institutes i ON i.institute_id = o.institute_id
                LEFT JOIN auth_credentials c ON c.officer_id = o.officer_id
                ORDER BY o.full_name';
        $rows = $this->pdo->query($sql)->fetchAll();

        $roleStmt = $this->pdo->query(
            'SELECT officer_id, role_code, institute_scope, valid_until FROM officer_roles ORDER BY role_code'
        );
        $rolesByOfficer = [];
        foreach ($roleStmt->fetchAll() as $r) {
            $oid = (int) $r['officer_id'];
            $rolesByOfficer[$oid][] = $r;
        }

        $result = [];
        foreach ($rows as $row) {
            $oid = (int) $row['officer_id'];
            $roleRows = $rolesByOfficer[$oid] ?? [];
            $roles = [];
            foreach ($roleRows as $rr) {
                $roles[] = (string) $rr['role_code'];
            }
            $roles = array_values(array_unique($roles));
            $conflictKeys = json_decode((string) $row['dual_hat_conflict_keys'], true);
            $result[] = [
                'officer_id' => $oid,
                'full_name' => (string) $row['full_name'],
                'first_name' => (string) ($row['first_name'] ?? ''),
                'middle_name' => (string) ($row['middle_name'] ?? ''),
                'last_name' => (string) ($row['last_name'] ?? ''),
                'honorific' => (string) ($row['honorific'] ?? ''),
                'credentials' => (string) ($row['credentials'] ?? ''),
                'formal_name' => self::formatFormalName($row),
                'institutional_title' => (string) $row['institutional_title'],
                'committee_designation' => (string) ($row['committee_designation'] ?? ''),
                'institute_code' => $row['institute_code'],
                'dual_hat_conflict_keys' => is_array($conflictKeys) ? $conflictKeys : [],
                'is_active' => (int) $row['is_active'] === 1,
                'login_id' => $row['login_id'],
                'credential_enabled' => $row['credential_enabled'] !== null ? ((int) $row['credential_enabled'] === 1) : false,
                'roles' => $roles,
                'role_assignments' => $roleRows,
            ];
        }
        return $result;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOfficerByName(string $fullName): ?array
    {
        foreach ($this->listOfficersWithRoles() as $officer) {
            if (strcasecmp((string) $officer['full_name'], $fullName) === 0) {
                return $officer;
            }
        }
        return null;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findOfficerById(int $officerId): ?array
    {
        foreach ($this->listOfficersWithRoles() as $officer) {
            if ((int) $officer['officer_id'] === $officerId) {
                return $officer;
            }
        }
        return null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listPicMappings(): array
    {
        $sql = "SELECT o.officer_id, o.full_name, o.institutional_title,
                       GROUP_CONCAT(DISTINCT d.eval_area ORDER BY d.eval_area SEPARATOR '||') AS areas_str
                FROM officers o
                INNER JOIN v3_deliverables d ON d.lead_officer_id = o.officer_id AND d.archived_at IS NULL
                WHERE o.is_active = 1
                GROUP BY o.officer_id, o.full_name, o.institutional_title
                ORDER BY o.full_name ASC";
        $rows = $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
        $out = [];
        foreach ($rows as $row) {
            $areasRaw = trim((string) ($row['areas_str'] ?? ''));
            $out[] = [
                'pic_code' => 'PIC-' . str_pad((string) $row['officer_id'], 3, '0', STR_PAD_LEFT),
                'letter_ref' => 'ACTS-2026-RQAT',
                'assigned_areas' => $areasRaw !== '' ? explode('||', $areasRaw) : [],
                'officer_id' => (int) $row['officer_id'],
                'full_name' => (string) $row['full_name'],
                'institutional_title' => (string) $row['institutional_title'],
            ];
        }
        return $out;
    }

    /**
     * @param list<string> $roleCodes
     */
    public function replaceOfficerRoles(int $officerId, array $roleCodes, ?string $instituteScope = null, ?string $validUntil = null): void
    {
        $this->pdo->beginTransaction();
        try {
            $del = $this->pdo->prepare('DELETE FROM officer_roles WHERE officer_id = ?');
            $del->execute([$officerId]);

            $ins = $this->pdo->prepare(
                'INSERT INTO officer_roles (officer_id, role_code, institute_scope, valid_until) VALUES (?, ?, ?, ?)'
            );
            foreach (array_values(array_unique($roleCodes)) as $role) {
                $ins->execute([$officerId, $role, $instituteScope, $validUntil]);
            }
            $this->pdo->commit();
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param list<string> $roleCodes
     * @param list<string> $dualHatKeys
     */
    public function createOfficer(
        string $fullName,
        string $institutionalTitle,
        ?int $instituteId,
        array $roleCodes,
        array $dualHatKeys = [],
        string $firstName = '',
        string $middleName = '',
        string $lastName = '',
        string $honorific = '',
        string $credentials = '',
        string $committeeDesignation = ''
    ): int {
        $f = trim($firstName);
        $m = trim($middleName);
        $l = trim($lastName);
        $cleanName = trim($fullName);
        if ($cleanName === '' && $f !== '' && $l !== '') {
            $cleanName = strtoupper($l . ', ' . $f);
        } elseif ($cleanName !== '' && $f === '' && $l === '') {
            if (str_contains($cleanName, ',')) {
                [$lp, $fp] = array_pad(explode(',', $cleanName, 2), 2, '');
                $l = trim($lp);
                $f = trim($fp);
            } else {
                $parts = preg_split('/\s+/', $cleanName) ?: [];
                $l = count($parts) > 1 ? (string) array_pop($parts) : $cleanName;
                $f = trim(implode(' ', $parts));
            }
        }
        $cleanTitle = trim($institutionalTitle);
        if ($cleanName === '' || $cleanTitle === '') {
            throw new \RuntimeException('First name, last name, and institutional title are required.', 422);
        }
        if ($this->findOfficerByName($cleanName) !== null) {
            throw new \RuntimeException('An officer with that full name already exists.', 422);
        }
        $cleanRoles = array_values(array_unique(array_filter(array_map('trim', $roleCodes), static fn (string $r): bool => $r !== '')));
        if ($cleanRoles === []) {
            $cleanRoles = ['PIC'];
        }
        $cleanKeys = array_values(array_unique(array_filter(array_map('trim', $dualHatKeys), static fn (string $k): bool => $k !== '')));

        $this->pdo->beginTransaction();
        try {
            $ins = $this->pdo->prepare(
                'INSERT INTO officers (full_name, first_name, middle_name, last_name, honorific, credentials, institutional_title, committee_designation, institute_id, dual_hat_conflict_keys, is_active)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)'
            );
            $ins->execute([
                $cleanName,
                $f,
                $m,
                $l,
                trim($honorific),
                trim($credentials),
                $cleanTitle,
                trim($committeeDesignation),
                $instituteId !== null && $instituteId > 0 ? $instituteId : null,
                json_encode($cleanKeys, JSON_THROW_ON_ERROR),
            ]);
            $officerId = (int) $this->pdo->lastInsertId();

            $rIns = $this->pdo->prepare(
                'INSERT INTO officer_roles (officer_id, role_code, institute_scope, valid_until) VALUES (?, ?, NULL, NULL)'
            );
            foreach ($cleanRoles as $role) {
                $rIns->execute([$officerId, $role]);
            }
            $this->pdo->commit();
            return $officerId;
        } catch (\Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    public function updateOfficerProfile(int $officerId, array $data): void
    {
        $first = trim((string) ($data['first_name'] ?? ''));
        $middle = trim((string) ($data['middle_name'] ?? ''));
        $last = trim((string) ($data['last_name'] ?? ''));
        $honorific = trim((string) ($data['honorific'] ?? ''));
        $credentials = trim((string) ($data['credentials'] ?? ''));
        $instTitle = trim((string) ($data['institutional_title'] ?? ''));
        $commDesig = trim((string) ($data['committee_designation'] ?? ''));
        if ($first === '' || $last === '' || $instTitle === '') {
            throw new \RuntimeException('First name, last name, and institutional title are required.', 422);
        }
        $canonicalFull = strtoupper($last . ', ' . $first);
        $upd = $this->pdo->prepare(
            'UPDATE officers
             SET full_name = ?, first_name = ?, middle_name = ?, last_name = ?,
                 honorific = ?, credentials = ?, institutional_title = ?, committee_designation = ?
             WHERE officer_id = ?'
        );
        $upd->execute([$canonicalFull, $first, $middle, $last, $honorific, $credentials, $instTitle, $commDesig, $officerId]);
    }
}
