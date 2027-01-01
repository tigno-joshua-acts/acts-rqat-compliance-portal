<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;
use Throwable;

final class CycleService
{
    /** @var list<string> */
    public const VALID_STAGES = ['GP', 'RENEWAL', 'GR'];

    /** @var list<string> */
    public const VALID_STATUSES = ['ACTIVE', 'LOCKED', 'ARCHIVED'];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function normalizeAcademicYear(string $raw): string
    {
        $normalized = trim(str_replace(["\u{2013}", "\u{2014}"], '-', $raw));
        if (!preg_match('/^AY\s*(\d{4})-(\d{4})$/', $normalized, $m)) {
            throw new RuntimeException('academic_year must match "AY YYYY-YYYY".', 422);
        }
        $start = (int) $m[1];
        $end = (int) $m[2];
        if ($end !== $start + 1) {
            throw new RuntimeException('academic_year end year must be start year + 1.', 422);
        }
        return 'AY ' . $start . '-' . $end;
    }

    /**
     * @return list<string>
     */
    public static function parseProgramScope(array $cycle): array
    {
        $csv = trim((string) ($cycle['program_scope_csv'] ?? ''));
        if ($csv === '') {
            $code = strtoupper(trim((string) ($cycle['program_code'] ?? '')));
            return ($code !== '' && $code !== 'INST_BATCH') ? [$code] : [];
        }
        $parts = array_values(array_unique(array_filter(array_map(
            static fn (string $p): string => strtoupper(trim($p)),
            explode(',', $csv)
        ), static fn (string $p): bool => $p !== '')));
        return $parts;
    }

    public static function stageLabel(string $stage): string
    {
        return match (strtoupper($stage)) {
            'RENEWAL' => 'Permit Renewal',
            'GR' => 'Government Recognition',
            default => 'Initial GP',
        };
    }

    public function part1SourceCycleId(array $cycle): int
    {
        $host = (int) ($cycle['part1_host_cycle_id'] ?? 0);
        return $host > 0 ? $host : (int) $cycle['cycle_id'];
    }

    public static function nextAcademicYear(string $academicYear): string
    {
        if (preg_match('/(\d{4})\s*[-–]\s*(\d{4})/', $academicYear, $m)) {
            $s = (int) $m[1] + 1;
            $e = (int) $m[2] + 1;
            return sprintf('AY %d-%d', $s, $e);
        }
        $y = (int) gmdate('Y');
        return sprintf('AY %d-%d', $y + 1, $y + 2);
    }

    /**
     * @return list<array{program_code: string, program_name: string}>
     */
    public function listActivePrograms(): array
    {
        $rows = $this->pdo->query(
            'SELECT program_code, title AS program_name FROM psg_catalog ORDER BY is_custom ASC, program_code ASC'
        )->fetchAll(PDO::FETCH_ASSOC);
        if (is_array($rows) && $rows !== []) {
            return $rows;
        }
        return [
            ['program_code' => 'BSCS', 'program_name' => 'Bachelor of Science in Computer Science'],
            ['program_code' => 'BSEMC', 'program_name' => 'Bachelor of Science in Entertainment and Multimedia Computing'],
            ['program_code' => 'BSIS', 'program_name' => 'Bachelor of Science in Information Systems'],
        ];
    }

    /**
     * @param list<string> $targetPrograms
     * @return array{source_cycle: array<string, mixed>, total_to_clone: int, part1_count: int, part2_count: int}
     */
    public function previewCarryForward(int $sourceCycleId, array $targetPrograms, bool $includePart1): array
    {
        $src = $this->getCycle($sourceCycleId);
        if ($src === null) {
            throw new RuntimeException('Source cycle not found.', 404);
        }
        $stmt = $this->pdo->prepare(
            'SELECT deliverable_id FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL ORDER BY deliverable_id ASC'
        );
        $stmt->execute([$sourceCycleId]);
        $mapStmt = $this->pdo->prepare(
            'SELECT m.program_code, m.section_id, s.part_type
             FROM v4_deliverable_criteria_map m
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             WHERE m.deliverable_id = ?'
        );

        $total = 0;
        $part1 = 0;
        $part2 = 0;
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $did) {
            $match = $this->matchCarryForwardMaps($mapStmt, (int) $did, $targetPrograms, $includePart1);
            if (!$match['include']) {
                continue;
            }
            $total++;
            if ($match['has_part1']) {
                $part1++;
            } else {
                $part2++;
            }
        }
        return [
            'source_cycle' => $src,
            'total_to_clone' => $total,
            'part1_count' => $part1,
            'part2_count' => $part2,
        ];
    }

    /**
     * @param array{academic_year?: string, stage?: string, cycle_status?: string, program_code?: string} $filters
     * @return list<array<string, mixed>>
     */
    public function listCycles(array $filters = []): array
    {
        $where = ['1=1'];
        $params = [];
        if (!empty($filters['academic_year'])) {
            $where[] = 'c.academic_year = ?';
            $params[] = self::normalizeAcademicYear((string) $filters['academic_year']);
        }
        if (!empty($filters['stage'])) {
            $where[] = 'c.stage = ?';
            $params[] = strtoupper(trim((string) $filters['stage']));
        }
        if (!empty($filters['cycle_status'])) {
            $where[] = 'c.cycle_status = ?';
            $params[] = strtoupper(trim((string) $filters['cycle_status']));
        }
        if (!empty($filters['program_code'])) {
            $prog = strtoupper(trim((string) $filters['program_code']));
            $where[] = '(c.program_code = ? OR FIND_IN_SET(?, c.program_scope_csv) > 0)';
            $params[] = $prog;
            $params[] = $prog;
        }

        $sql = 'SELECT c.*,
                    (SELECT COUNT(*) FROM v3_deliverables d WHERE d.cycle_id = c.cycle_id AND d.archived_at IS NULL) AS own_deliverable_count,
                    (SELECT COUNT(*) FROM v3_deliverables d WHERE d.cycle_id = c.cycle_id AND d.archived_at IS NULL AND d.v4_status = \'Finalized\') AS own_finalized_count,
                    (CASE WHEN c.part1_host_cycle_id IS NULL THEN 0 ELSE (
                        SELECT COUNT(DISTINCT d.deliverable_id)
                        FROM v3_deliverables d
                        INNER JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
                        INNER JOIN instrument_sections s ON s.section_id = m.section_id AND s.part_type = \'PART_I\'
                        WHERE d.cycle_id = c.part1_host_cycle_id AND d.archived_at IS NULL
                    ) END) AS shared_part1_count,
                    (CASE WHEN c.part1_host_cycle_id IS NULL THEN 0 ELSE (
                        SELECT COUNT(DISTINCT d.deliverable_id)
                        FROM v3_deliverables d
                        INNER JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
                        INNER JOIN instrument_sections s ON s.section_id = m.section_id AND s.part_type = \'PART_I\'
                        WHERE d.cycle_id = c.part1_host_cycle_id AND d.archived_at IS NULL AND d.v4_status = \'Finalized\'
                    ) END) AS shared_part1_finalized_count
                FROM compliance_cycles c
                WHERE ' . implode(' AND ', $where) . '
                ORDER BY c.is_default DESC, c.academic_year DESC, c.cycle_id ASC';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll();
        return is_array($rows) ? $rows : [];
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getCycle(int $cycleId): ?array
    {
        if ($cycleId <= 0) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT * FROM compliance_cycles WHERE cycle_id = ?');
        $stmt->execute([$cycleId]);
        $row = $stmt->fetch();
        return is_array($row) ? $row : null;
    }

    /**
     * @return array<string, mixed>
     */
    public function getDefaultCycle(): array
    {
        $row = $this->pdo->query(
            'SELECT * FROM compliance_cycles ORDER BY is_default DESC, (cycle_status = \'ACTIVE\') DESC, cycle_id ASC LIMIT 1'
        )->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('No compliance cycles configured.', 500);
        }
        return $row;
    }

    /**
     * Read-only cycle resolution: GET ?cycle_id= overrides view only without mutating auth_sessions.
     *
     * @param array<string, mixed> $session
     * @return array<string, mixed>
     */
    public function resolveActiveCycle(array $session, ?int $queryCycleId = null): array
    {
        if ($queryCycleId !== null && $queryCycleId > 0) {
            $qCycle = $this->getCycle($queryCycleId);
            if ($qCycle !== null) {
                return $qCycle;
            }
        }
        $sessCycleId = (int) ($session['active_cycle_id'] ?? 0);
        if ($sessCycleId > 0) {
            $sCycle = $this->getCycle($sessCycleId);
            if ($sCycle !== null) {
                return $sCycle;
            }
        }
        return $this->getDefaultCycle();
    }

    /**
     * @return array<string, mixed>
     */
    public function requireWritableCycle(int $cycleId): array
    {
        $cycle = $this->getCycle($cycleId);
        if ($cycle === null) {
            throw new RuntimeException('Compliance cycle not found.', 404);
        }
        if ((string) $cycle['cycle_status'] !== 'ACTIVE') {
            throw new RuntimeException(
                'Cycle "' . (string) $cycle['cycle_title'] . '" is ' . (string) $cycle['cycle_status'] . ' (read-only).',
                423
            );
        }
        return $cycle;
    }

    /**
     * @param array<string, mixed> $payload
     * @return array{cycle: array<string, mixed>, cloned_count: int}
     */
    public function createCycle(array $payload, int $actorOfficerId): array
    {
        $ay = self::normalizeAcademicYear((string) ($payload['academic_year'] ?? ''));
        $stage = strtoupper(trim((string) ($payload['stage'] ?? 'GP')));
        if (!in_array($stage, self::VALID_STAGES, true)) {
            throw new RuntimeException('Invalid stage. Expected GP, RENEWAL, or GR.', 422);
        }

        $programCode = strtoupper(trim((string) ($payload['program_code'] ?? '')));
        $scopeCsv = strtoupper(trim((string) ($payload['program_scope_csv'] ?? $programCode)));
        $scopeList = array_values(array_unique(array_filter(array_map('trim', explode(',', $scopeCsv)), static fn (string $s): bool => $s !== '')));
        if ($programCode === '' || $scopeList === []) {
            throw new RuntimeException('program_code and program_scope_csv are required.', 422);
        }
        $this->validateProgramsExist($scopeList);
        $scopeCsv = implode(',', $scopeList);

        $title = trim((string) ($payload['cycle_title'] ?? ''));
        if (strlen($title) < 3 || strlen($title) > 190) {
            throw new RuntimeException('cycle_title must be 3 to 190 characters.', 422);
        }
        $chedRef = substr(trim((string) ($payload['ched_ref_no'] ?? '')), 0, 80);

        $gateDate = $this->validateOptionalDate((string) ($payload['internal_gate_date'] ?? ''));
        $hardStopDate = $this->validateOptionalDate((string) ($payload['ched_hard_stop_date'] ?? ''));
        if ($gateDate !== null && $hardStopDate !== null && $gateDate > $hardStopDate) {
            throw new RuntimeException('internal_gate_date must be on or before ched_hard_stop_date.', 422);
        }

        $cycleCode = strtoupper(trim((string) ($payload['cycle_code'] ?? '')));
        if ($cycleCode === '') {
            $ayCompact = str_replace(['AY ', ' '], ['', ''], $ay);
            $cycleCode = substr($ayCompact . '-' . $stage . '-' . $programCode, 0, 64);
        }
        if (!preg_match('/^[A-Z0-9-]{1,64}$/', $cycleCode)) {
            throw new RuntimeException('cycle_code must match ^[A-Z0-9-]{1,64}$.', 422);
        }

        $dupCheck = $this->pdo->prepare('SELECT cycle_id FROM compliance_cycles WHERE cycle_code = ?');
        $dupCheck->execute([$cycleCode]);
        if ($dupCheck->fetchColumn() !== false) {
            throw new RuntimeException('A compliance cycle with cycle_code "' . $cycleCode . '" already exists.', 409);
        }

        $inheritPart1 = !array_key_exists('inherit_part1', $payload) || filter_var($payload['inherit_part1'], FILTER_VALIDATE_BOOLEAN);
        $sourceCycleId = isset($payload['source_cycle_id']) && (int) $payload['source_cycle_id'] > 0
            ? (int) $payload['source_cycle_id']
            : null;
        if ($sourceCycleId !== null && $this->getCycle($sourceCycleId) === null) {
            throw new RuntimeException('Source cycle not found.', 404);
        }

        $this->pdo->beginTransaction();
        try {
            $part1HostId = null;
            if ($inheritPart1) {
                $hostStmt = $this->pdo->prepare(
                    'SELECT cycle_id FROM compliance_cycles WHERE academic_year = ? AND part1_host_cycle_id IS NULL ORDER BY cycle_id ASC LIMIT 1 FOR UPDATE'
                );
                $hostStmt->execute([$ay]);
                $existingHost = $hostStmt->fetchColumn();
                if ($existingHost !== false) {
                    $part1HostId = (int) $existingHost;
                }
            }

            $ins = $this->pdo->prepare(
                'INSERT INTO compliance_cycles (
                    cycle_code, academic_year, program_code, program_scope_csv, stage,
                    cycle_title, ched_ref_no, internal_gate_date, ched_hard_stop_date,
                    part1_host_cycle_id, source_cycle_id, cycle_status, is_default, created_by_officer_id
                 ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'ACTIVE\', 0, ?)'
            );
            $ins->execute([
                $cycleCode,
                $ay,
                $programCode,
                $scopeCsv,
                $stage,
                $title,
                $chedRef,
                $gateDate,
                $hardStopDate,
                $part1HostId,
                $sourceCycleId,
                $actorOfficerId > 0 ? $actorOfficerId : null,
            ]);
            $newCycleId = (int) $this->pdo->lastInsertId();

            $clonedCount = 0;
            if ($sourceCycleId !== null) {
                $clonedCount = $this->cloneDeliverables($sourceCycleId, $newCycleId, $scopeList, $part1HostId === null, $gateDate);
            }

            $this->logAudit($actorOfficerId, 'CYCLE_CREATED', [
                'cycle_id' => $newCycleId,
                'cycle_code' => $cycleCode,
                'academic_year' => $ay,
                'stage' => $stage,
                'part1_host_cycle_id' => $part1HostId,
                'source_cycle_id' => $sourceCycleId,
                'cloned_count' => $clonedCount,
            ]);

            $this->pdo->commit();
            $created = $this->getCycle($newCycleId);
            if ($created === null) {
                throw new RuntimeException('Failed to load created cycle.', 500);
            }
            return ['cycle' => $created, 'cloned_count' => $clonedCount];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function updateCycleMetadata(int $cycleId, array $payload, int $actorOfficerId): array
    {
        $existing = $this->requireWritableCycle($cycleId);
        $title = trim((string) ($payload['cycle_title'] ?? $existing['cycle_title']));
        if (strlen($title) < 3 || strlen($title) > 190) {
            throw new RuntimeException('cycle_title must be 3 to 190 characters.', 422);
        }
        $chedRef = substr(trim((string) ($payload['ched_ref_no'] ?? $existing['ched_ref_no'] ?? '')), 0, 80);
        $gateDate = array_key_exists('internal_gate_date', $payload)
            ? $this->validateOptionalDate((string) $payload['internal_gate_date'])
            : ($existing['internal_gate_date'] ?? null);
        $hardStopDate = array_key_exists('ched_hard_stop_date', $payload)
            ? $this->validateOptionalDate((string) $payload['ched_hard_stop_date'])
            : ($existing['ched_hard_stop_date'] ?? null);
        if ($gateDate !== null && $hardStopDate !== null && $gateDate > $hardStopDate) {
            throw new RuntimeException('internal_gate_date must be on or before ched_hard_stop_date.', 422);
        }

        $scopeCsv = (string) ($existing['program_scope_csv'] ?? $existing['program_code']);
        $primaryProg = (string) $existing['program_code'];
        if (array_key_exists('program_scope_csv', $payload)) {
            $rawScope = strtoupper(trim((string) $payload['program_scope_csv']));
            $scopeList = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawScope)), static fn (string $p): bool => $p !== '')));
            if ($scopeList === []) {
                throw new RuntimeException('Select at least one program in program_scope_csv.', 422);
            }
            $this->validateProgramsExist($scopeList);
            $scopeCsv = implode(',', $scopeList);
            if (!in_array($primaryProg, $scopeList, true)) {
                $primaryProg = $scopeList[0];
            }
        }

        $this->pdo->prepare(
            'UPDATE compliance_cycles
             SET cycle_title = ?, ched_ref_no = ?, internal_gate_date = ?, ched_hard_stop_date = ?, program_code = ?, program_scope_csv = ?
             WHERE cycle_id = ?'
        )->execute([$title, $chedRef, $gateDate, $hardStopDate, $primaryProg, $scopeCsv, $cycleId]);

        $this->logAudit($actorOfficerId, 'CYCLE_UPDATED', [
            'cycle_id' => $cycleId,
            'cycle_title' => $title,
            'ched_ref_no' => $chedRef,
            'internal_gate_date' => $gateDate,
            'ched_hard_stop_date' => $hardStopDate,
            'program_code' => $primaryProg,
            'program_scope_csv' => $scopeCsv,
        ]);

        $updated = $this->getCycle($cycleId);
        if ($updated === null) {
            throw new RuntimeException('Compliance cycle not found.', 404);
        }
        return $updated;
    }

    /**
     * @return array<string, mixed>
     */
    public function updateCycleStatus(int $cycleId, string $newStatus, int $actorOfficerId): array
    {
        $status = strtoupper(trim($newStatus));
        if (!in_array($status, self::VALID_STATUSES, true)) {
            throw new RuntimeException('Invalid cycle_status.', 422);
        }
        $cycle = $this->getCycle($cycleId);
        if ($cycle === null) {
            throw new RuntimeException('Compliance cycle not found.', 404);
        }

        if ($status !== 'ACTIVE') {
            if ((int) $cycle['is_default'] === 1) {
                throw new RuntimeException('Promote another ACTIVE cycle as default before locking or archiving this cycle.', 422);
            }
            $activeCount = (int) $this->pdo->query("SELECT COUNT(*) FROM compliance_cycles WHERE cycle_status = 'ACTIVE'")->fetchColumn();
            if ((string) $cycle['cycle_status'] === 'ACTIVE' && $activeCount <= 1) {
                throw new RuntimeException('Cannot lock or archive the last remaining ACTIVE cycle.', 422);
            }
            $childStmt = $this->pdo->prepare(
                "SELECT COUNT(*) FROM compliance_cycles WHERE part1_host_cycle_id = ? AND cycle_status = 'ACTIVE'"
            );
            $childStmt->execute([$cycleId]);
            if ((int) $childStmt->fetchColumn() > 0) {
                throw new RuntimeException('Cannot lock or archive a Part I host cycle while active child cycles depend on it. Transfer Part I host ownership first.', 422);
            }
        }

        $stmt = $this->pdo->prepare(
            'UPDATE compliance_cycles
             SET cycle_status = ?,
                 locked_by_officer_id = CASE WHEN ? = \'ACTIVE\' THEN NULL ELSE ? END,
                 locked_at = CASE WHEN ? = \'ACTIVE\' THEN NULL ELSE NOW() END
             WHERE cycle_id = ?'
        );
        $actor = $actorOfficerId > 0 ? $actorOfficerId : null;
        $stmt->execute([$status, $status, $actor, $status, $cycleId]);

        $this->logAudit($actorOfficerId, 'CYCLE_STATUS_CHANGED', [
            'cycle_id' => $cycleId,
            'from_status' => $cycle['cycle_status'],
            'to_status' => $status,
        ]);

        return $this->getCycle($cycleId) ?? $cycle;
    }

    /**
     * @return array<string, mixed>
     */
    public function setDefaultCycle(int $cycleId, int $actorOfficerId): array
    {
        $cycle = $this->requireWritableCycle($cycleId);
        $this->pdo->beginTransaction();
        try {
            $this->pdo->exec('UPDATE compliance_cycles SET is_default = 0 WHERE is_default = 1');
            $this->pdo->prepare('UPDATE compliance_cycles SET is_default = 1 WHERE cycle_id = ?')->execute([$cycleId]);
            $this->logAudit($actorOfficerId, 'CYCLE_DEFAULT_CHANGED', ['cycle_id' => $cycleId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
        return $this->getCycle($cycleId) ?? $cycle;
    }

    /**
     * @return array{from_cycle_id: int, to_cycle_id: int, moved_deliverables: int, updated_children: int}
     */
    public function transferPart1Host(int $fromCycleId, int $toCycleId, int $actorOfficerId): array
    {
        if ($fromCycleId <= 0 || $toCycleId <= 0 || $fromCycleId === $toCycleId) {
            throw new RuntimeException('from_cycle_id and to_cycle_id must be distinct valid cycles.', 422);
        }

        $this->pdo->beginTransaction();
        try {
            $ids = [$fromCycleId, $toCycleId];
            sort($ids, SORT_NUMERIC);
            $lockStmt = $this->pdo->prepare('SELECT * FROM compliance_cycles WHERE cycle_id IN (?, ?) ORDER BY cycle_id ASC FOR UPDATE');
            $lockStmt->execute($ids);
            $rows = [];
            foreach ($lockStmt->fetchAll() as $r) {
                $rows[(int) $r['cycle_id']] = $r;
            }
            $from = $rows[$fromCycleId] ?? null;
            $to = $rows[$toCycleId] ?? null;
            if ($from === null || $to === null) {
                throw new RuntimeException('Source or target cycle not found.', 404);
            }
            if ((string) $from['academic_year'] !== (string) $to['academic_year']) {
                throw new RuntimeException('Part I host transfer requires both cycles to be in the same Academic Year.', 422);
            }
            if ((string) $from['cycle_status'] !== 'ACTIVE' || (string) $to['cycle_status'] !== 'ACTIVE') {
                throw new RuntimeException('Both cycles must be ACTIVE for Part I host transfer.', 422);
            }
            if ($from['part1_host_cycle_id'] !== null) {
                throw new RuntimeException('from_cycle_id is not a Part I host cycle.', 422);
            }

            // Lock all cycles in this AY
            $this->pdo->prepare('SELECT cycle_id FROM compliance_cycles WHERE academic_year = ? ORDER BY cycle_id ASC FOR UPDATE')
                ->execute([(string) $from['academic_year']]);

            // Ensure target does not already have conflicting PART_I deliverables
            $toPart1Count = $this->pdo->prepare(
                "SELECT COUNT(DISTINCT d.deliverable_id)
                 FROM v3_deliverables d
                 INNER JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
                 INNER JOIN instrument_sections s ON s.section_id = m.section_id
                 WHERE d.cycle_id = ? AND s.part_type = 'PART_I'"
            );
            $toPart1Count->execute([$toCycleId]);
            if ((int) $toPart1Count->fetchColumn() > 0) {
                throw new RuntimeException('Target cycle already owns Part I deliverables.', 409);
            }

            // Identify PART_I deliverable IDs on $fromCycleId
            $p1Stmt = $this->pdo->prepare(
                "SELECT DISTINCT d.deliverable_id
                 FROM v3_deliverables d
                 INNER JOIN v4_deliverable_criteria_map m ON m.deliverable_id = d.deliverable_id
                 INNER JOIN instrument_sections s ON s.section_id = m.section_id
                 WHERE d.cycle_id = ? AND s.part_type = 'PART_I'"
            );
            $p1Stmt->execute([$fromCycleId]);
            $p1Ids = array_map('intval', $p1Stmt->fetchAll(PDO::FETCH_COLUMN));

            $moved = 0;
            if ($p1Ids !== []) {
                $placeholders = implode(',', array_fill(0, count($p1Ids), '?'));
                $moveStmt = $this->pdo->prepare("UPDATE v3_deliverables SET cycle_id = ? WHERE deliverable_id IN ($placeholders)");
                $moveStmt->execute(array_merge([$toCycleId], $p1Ids));
                $moved = $moveStmt->rowCount();
            }

            // Move PART_I section states
            $this->pdo->prepare(
                "UPDATE v5_cycle_section_states st
                 INNER JOIN instrument_sections s ON s.section_id = st.section_id
                 SET st.cycle_id = ?
                 WHERE st.cycle_id = ? AND s.part_type = 'PART_I'"
            )->execute([$toCycleId, $fromCycleId]);

            // Update host pointers
            $this->pdo->prepare('UPDATE compliance_cycles SET part1_host_cycle_id = NULL WHERE cycle_id = ?')->execute([$toCycleId]);
            $updChildren = $this->pdo->prepare('UPDATE compliance_cycles SET part1_host_cycle_id = ? WHERE academic_year = ? AND cycle_id <> ?');
            $updChildren->execute([$toCycleId, (string) $from['academic_year'], $toCycleId]);

            $this->logAudit($actorOfficerId, 'PART1_HOST_TRANSFERRED', [
                'from_cycle_id' => $fromCycleId,
                'to_cycle_id' => $toCycleId,
                'moved_deliverables' => $moved,
            ]);

            $this->pdo->commit();
            return [
                'from_cycle_id' => $fromCycleId,
                'to_cycle_id' => $toCycleId,
                'moved_deliverables' => $moved,
                'updated_children' => $updChildren->rowCount(),
            ];
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param list<string> $targetPrograms
     */
    private function cloneDeliverables(
        int $sourceCycleId,
        int $targetCycleId,
        array $targetPrograms,
        bool $includePart1,
        ?string $defaultGateDate
    ): int {
        $srcStmt = $this->pdo->prepare(
            'SELECT * FROM v3_deliverables WHERE cycle_id = ? AND archived_at IS NULL ORDER BY deliverable_id ASC FOR UPDATE'
        );
        $srcStmt->execute([$sourceCycleId]);
        $sources = $srcStmt->fetchAll();

        $mapStmt = $this->pdo->prepare(
            'SELECT m.program_code, m.section_id, s.part_type
             FROM v4_deliverable_criteria_map m
             INNER JOIN instrument_sections s ON s.section_id = m.section_id
             WHERE m.deliverable_id = ?'
        );

        $insDeliv = $this->pdo->prepare(
            'INSERT INTO v3_deliverables (
                cycle_id, deliverable_key, ltr_code, item_code, eval_area, finding_summary,
                required_artifact, doc_code, eval_citation, program_scope, task_type,
                lead_officer_id, co_owner_officer_id, joint_role_hint, target_gate_date,
                v4_status, stage, for_review_url, for_review_drive_id, finalized_url, finalized_drive_id,
                lead_signed_at, joint_signed_at, wet_signed_physical, locked_pdf_verified,
                sync_status, hygiene_gate_status, current_gate, reviewer_officer_id, reviewed_at, review_notes,
                reassignment_requested_to_officer_id, reassignment_reason, completion_note,
                prior_deliverable_id, prior_pdf_url, row_version
            ) VALUES (
                ?, ?, ?, ?, ?, ?,
                ?, ?, ?, ?, ?,
                ?, ?, ?, ?,
                \'Not Started\', \'DRAFT\', \'\', \'\', \'\', \'\',
                NULL, NULL, 0, 0,
                \'LOCAL_ONLY\', \'PENDING\', 1, NULL, NULL, \'\',
                NULL, \'\', \'\',
                ?, ?, 1
            )'
        );
        $insMap = $this->pdo->prepare(
            'INSERT IGNORE INTO v4_deliverable_criteria_map (deliverable_id, program_code, section_id) VALUES (?, ?, ?)'
        );

        $cloned = 0;
        foreach ($sources as $src) {
            $match = $this->matchCarryForwardMaps($mapStmt, (int) $src['deliverable_id'], $targetPrograms, $includePart1);
            if (!$match['include']) {
                continue;
            }
            $matchingMaps = $match['maps'];

            $priorUrl = trim((string) ($src['finalized_url'] ?? ''));
            if ($priorUrl === '') {
                $priorUrl = trim((string) ($src['for_review_url'] ?? ''));
            }
            if ($priorUrl !== '' && !self::isValidHttpsUrl($priorUrl)) {
                $priorUrl = '';
            }

            $gateDate = $defaultGateDate ?? (string) $src['target_gate_date'];
            $insDeliv->execute([
                $targetCycleId,
                (string) $src['deliverable_key'],
                (string) $src['ltr_code'],
                (string) $src['item_code'],
                (string) $src['eval_area'],
                (string) $src['finding_summary'],
                (string) $src['required_artifact'],
                (string) $src['doc_code'],
                (string) $src['eval_citation'],
                (string) $src['program_scope'],
                (string) $src['task_type'],
                (int) $src['lead_officer_id'],
                $src['co_owner_officer_id'] !== null ? (int) $src['co_owner_officer_id'] : null,
                (string) $src['joint_role_hint'],
                $gateDate,
                (int) $src['deliverable_id'],
                $priorUrl,
            ]);
            $newDelivId = (int) $this->pdo->lastInsertId();
            foreach ($matchingMaps as $m) {
                $insMap->execute([$newDelivId, (string) $m['program_code'], (int) $m['section_id']]);
            }
            $cloned++;
        }

        return $cloned;
    }

    /**
     * @param list<string> $targetPrograms
     * @return array{include: bool, has_part1: bool, maps: list<array<string, mixed>>}
     */
    private function matchCarryForwardMaps(
        \PDOStatement $mapStmt,
        int $deliverableId,
        array $targetPrograms,
        bool $includePart1
    ): array {
        $mapStmt->execute([$deliverableId]);
        $maps = $mapStmt->fetchAll();
        $hasPart1 = false;
        $matchingMaps = [];
        foreach ($maps as $m) {
            if ((string) $m['part_type'] === 'PART_I') {
                $hasPart1 = true;
                if ($includePart1 && in_array((string) $m['program_code'], $targetPrograms, true)) {
                    $matchingMaps[] = $m;
                }
            } elseif (in_array((string) $m['program_code'], $targetPrograms, true)) {
                $matchingMaps[] = $m;
            }
        }
        if ($matchingMaps === []) {
            if ($hasPart1 && !$includePart1) {
                return ['include' => false, 'has_part1' => true, 'maps' => []];
            }
            if ($maps !== []) {
                return ['include' => false, 'has_part1' => $hasPart1, 'maps' => []];
            }
        }
        return ['include' => true, 'has_part1' => $hasPart1, 'maps' => $matchingMaps];
    }

    /**
     * @param list<string> $programs
     */
    private function validateProgramsExist(array $programs): void
    {
        $existing = $this->pdo->query('SELECT program_code FROM psg_catalog')->fetchAll(PDO::FETCH_COLUMN);
        $validSet = array_flip(array_map(static fn (mixed $v): string => strtoupper(trim((string) $v)), $existing));
        if ($validSet === []) {
            return;
        }
        foreach ($programs as $p) {
            if ($p !== 'INST_BATCH' && !isset($validSet[$p])) {
                throw new RuntimeException('Unknown program_code in program_scope_csv: ' . $p, 422);
            }
        }
    }

    private function validateOptionalDate(string $raw): ?string
    {
        $val = trim($raw);
        if ($val === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $val)) {
            throw new RuntimeException('Date fields must use ISO format.', 422);
        }
        return $val;
    }

    public static function isValidHttpsUrl(string $url): bool
    {
        if (strlen($url) > 512) {
            return false;
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            return false;
        }
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https') {
            return false;
        }
        if (empty($parts['host']) || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }
        return true;
    }

    /**
     * @param array<string, mixed> $detail
     */
    private function logAudit(int $actorOfficerId, string $eventType, array $detail): void
    {
        $stmt = $this->pdo->prepare(
            'INSERT INTO security_audit_logs (actor_officer_id, event_type, detail_json, ip_address)
             VALUES (?, ?, ?, ?)'
        );
        $stmt->execute([
            $actorOfficerId > 0 ? $actorOfficerId : null,
            $eventType,
            json_encode($detail, JSON_THROW_ON_ERROR),
            (string) ($_SERVER['REMOTE_ADDR'] ?? '127.0.0.1'),
        ]);
    }
}
