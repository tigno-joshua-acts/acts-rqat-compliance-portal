<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;

final class RosterRepository
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listInstitutes(): array
    {
        return $this->pdo->query('SELECT institute_id, code, name FROM institutes ORDER BY code')->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listOfficersWithRoles(): array
    {
        $sql = 'SELECT o.officer_id, o.full_name, o.institutional_title, o.dual_hat_conflict_keys, o.is_active,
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
                'institutional_title' => (string) $row['institutional_title'],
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
        $sql = 'SELECT m.pic_code, m.letter_ref, m.assigned_areas_json, o.officer_id, o.full_name, o.institutional_title
                FROM pic_deliverable_mappings m
                INNER JOIN officers o ON o.officer_id = m.officer_id
                ORDER BY m.pic_code';
        $rows = $this->pdo->query($sql)->fetchAll();
        foreach ($rows as &$row) {
            $decoded = json_decode((string) $row['assigned_areas_json'], true);
            $row['assigned_areas'] = is_array($decoded) ? $decoded : [];
        }
        return $rows;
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
        array $dualHatKeys = []
    ): int {
        $cleanName = trim($fullName);
        $cleanTitle = trim($institutionalTitle);
        if ($cleanName === '' || $cleanTitle === '') {
            throw new \RuntimeException('Full name and institutional title are required.', 422);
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
                'INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active)
                 VALUES (?, ?, ?, ?, 1)'
            );
            $ins->execute([
                $cleanName,
                $cleanTitle,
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
}
