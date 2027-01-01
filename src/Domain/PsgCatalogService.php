<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;

final class PsgCatalogService
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function seedFromJson(string $psgCatalogPath): int
    {
        $raw = file_get_contents($psgCatalogPath);
        if ($raw === false) {
            throw new RuntimeException('Unable to read PSG catalog JSON.');
        }
        $data = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $programs = $data['programs'] ?? [];
        if (!is_array($programs)) {
            throw new RuntimeException('Invalid PSG catalog JSON structure.');
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO psg_catalog (program_code, title, cmo_basis, institute_code, total_units, is_custom, metadata_json)
             VALUES (?, ?, ?, ?, ?, 0, ?)
             ON DUPLICATE KEY UPDATE
                title = IF(is_custom = 0, VALUES(title), title),
                cmo_basis = IF(is_custom = 0, VALUES(cmo_basis), cmo_basis),
                institute_code = IF(is_custom = 0, VALUES(institute_code), institute_code),
                metadata_json = IF(is_custom = 0, VALUES(metadata_json), metadata_json)'
        );

        $count = 0;
        foreach ($programs as $code => $info) {
            if (!is_array($info)) {
                continue;
            }
            $totalUnits = (int) ($info['total_units'] ?? (
                (int) ($info['ge_units'] ?? 0)
                + (int) ($info['pe_units'] ?? 0)
                + (int) ($info['nstp_units'] ?? 0)
                + (int) ($info['additional_math_units'] ?? 0)
                + (int) ($info['min_prof_elective_units'] ?? 0)
                + (int) ($info['ojt_min_units'] ?? 0)
            ));
            $progCode = strtoupper(trim((string) $code));
            $instCode = strtoupper(trim((string) ($info['institute'] ?? 'IICT')));
            $stmt->execute([
                $progCode,
                trim((string) ($info['title'] ?? '')),
                trim((string) ($info['cmo'] ?? '')),
                $instCode,
                $totalUnits,
                json_encode($info, JSON_THROW_ON_ERROR),
            ]);
            $this->syncProgramInstitute($progCode, $instCode);
            $count++;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $input
     */
    public function upsertCustom(array $input): void
    {
        $code = strtoupper(trim((string) ($input['program_code'] ?? '')));
        $title = trim((string) ($input['title'] ?? ''));
        $cmo = trim((string) ($input['cmo_basis'] ?? ''));
        $institute = strtoupper(trim((string) ($input['institute_code'] ?? '')));
        $units = (int) ($input['total_units'] ?? 0);
        $meta = $input['metadata'] ?? [];

        if ($code === '') {
            throw new RuntimeException('Program code is required.', 422);
        }
        if ($title === '' || $cmo === '' || $institute === '') {
            throw new RuntimeException('Title, CMO basis, and institute code are required.', 422);
        }
        if ($units < 0 || $units > 300) {
            throw new RuntimeException('Total units must be between 0 and 300.', 422);
        }

        $stmt = $this->pdo->prepare(
            'INSERT INTO psg_catalog (program_code, title, cmo_basis, institute_code, total_units, is_custom, metadata_json)
             VALUES (?, ?, ?, ?, ?, 1, ?)
             ON DUPLICATE KEY UPDATE
                title = VALUES(title),
                cmo_basis = VALUES(cmo_basis),
                institute_code = VALUES(institute_code),
                total_units = VALUES(total_units),
                is_custom = 1,
                metadata_json = VALUES(metadata_json)'
        );
        $stmt->execute([
            $code,
            $title,
            $cmo,
            $institute,
            $units,
            json_encode(is_array($meta) ? $meta : [], JSON_THROW_ON_ERROR),
        ]);
        $this->syncProgramInstitute($code, $institute);
    }

    private function syncProgramInstitute(string $programCode, string $instituteCode): void
    {
        $this->pdo->prepare(
            'INSERT IGNORE INTO program_institutes (program_code, institute_id)
             SELECT ?, institute_id FROM institutes WHERE code = ? LIMIT 1'
        )->execute([$programCode, $instituteCode]);
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listAll(): array
    {
        $rows = $this->pdo->query(
            'SELECT program_code, title, cmo_basis, institute_code, total_units, is_custom, metadata_json
             FROM psg_catalog ORDER BY is_custom ASC, program_code ASC'
        )->fetchAll();

        $out = [];
        foreach ($rows as $row) {
            $meta = json_decode((string) $row['metadata_json'], true);
            $row['metadata'] = is_array($meta) ? $meta : [];
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function findByCode(string $programCode): ?array
    {
        $stmt = $this->pdo->prepare(
            'SELECT program_code, title, cmo_basis, institute_code, total_units, is_custom, metadata_json
             FROM psg_catalog WHERE program_code = ?'
        );
        $stmt->execute([strtoupper(trim($programCode))]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            return null;
        }
        $meta = json_decode((string) $row['metadata_json'], true);
        $row['metadata'] = is_array($meta) ? $meta : [];
        return $row;
    }
}
