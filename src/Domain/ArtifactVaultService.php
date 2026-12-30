<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;
use RuntimeException;
use Throwable;

final class ArtifactVaultService
{
    private const TEMPLATE_SPECS = [
        'FM001_LETTER_PORTRAIT' => ['ACTS-QA-FM-001', 'letter', 'portrait'],
        'FM001_LETTER_LANDSCAPE' => ['ACTS-QA-FM-001', 'letter', 'landscape'],
        'FM001_FOLIO_PORTRAIT' => ['ACTS-QA-FM-001', 'folio', 'portrait'],
        'FM001_FOLIO_LANDSCAPE' => ['ACTS-QA-FM-001', 'folio', 'landscape'],
        'FM002_LETTER' => ['ACTS-QA-FM-002', 'letter', 'portrait'],
        'FM002_FOLIO' => ['ACTS-QA-FM-002', 'folio', 'portrait'],
    ];

    private string $vaultDir;

    public function __construct(
        private readonly PDO $pdo,
        private readonly HygieneScannerService $scanner,
        ?string $vaultDir = null
    ) {
        $this->vaultDir = $vaultDir ?? (dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'vault');
        if (!is_dir($this->vaultDir)) {
            mkdir($this->vaultDir, 0775, true);
        }
    }

    /**
     * @param array<string, mixed> $input
     */
    public function registerArtifact(array $input, int $actorId): int
    {
        $class = trim((string) ($input['artifact_class'] ?? ''));
        $docCode = strtoupper(trim((string) ($input['doc_code'] ?? '')));
        $title = trim((string) ($input['title'] ?? ''));
        $unit = strtoupper(trim((string) ($input['unit_code'] ?? 'QA')));
        $docType = strtoupper(trim((string) ($input['doc_type'] ?? 'DOC')));
        $applicationId = isset($input['application_id']) && $input['application_id'] !== '' ? (int) $input['application_id'] : null;

        if ($title === '' || $docCode === '') {
            throw new RuntimeException('Document code and title are required.', 422);
        }

        $masterList = match ($class) {
            'maintained_doc' => 'LST-001',
            'executed_legal_instrument' => 'LST-002',
            'immutable_primary_record' => 'LST-003',
            default => throw new RuntimeException('Invalid artifact class.', 422),
        };

        if ($class === 'maintained_doc' && preg_match('/^ACTS-[A-Z]{2,6}-[A-Z]{2,5}-\d{3}$/', $docCode) !== 1) {
            throw new RuntimeException('Maintained document code must match ACTS-[UNIT]-[DOCTYPE]-[NNN].', 422);
        }
        if ($class === 'executed_legal_instrument' && preg_match('/^ACTS-\d{4}-(LTR|MEM|MOA)-\d{3}$/', $docCode) !== 1) {
            throw new RuntimeException('Legal instrument code must match ACTS-YYYY-LTR/MEM/MOA-NNN.', 422);
        }

        $retention = trim((string) ($input['retention_rule'] ?? ''));
        if ($retention === '') {
            $retention = $class === 'immutable_primary_record' ? 'Operational Primary Record' : 'GP/GR Compliance File';
        }

        $effDate = isset($input['effective_date']) && trim((string) $input['effective_date']) !== '' ? trim((string) $input['effective_date']) : null;
        $expDate = isset($input['expiry_date']) && trim((string) $input['expiry_date']) !== '' ? trim((string) $input['expiry_date']) : null;
        $counterparty = isset($input['counterparty']) && trim((string) $input['counterparty']) !== '' ? trim((string) $input['counterparty']) : null;

        $stmt = $this->pdo->prepare(
            'INSERT INTO artifacts
                (application_id, master_list_code, artifact_class, doc_code, title, unit_code, doc_type, retention_rule, counterparty, effective_date, expiry_date, created_by_officer_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([$applicationId, $masterList, $class, $docCode, $title, $unit, $docType, $retention, $counterparty, $effDate, $expDate, $actorId]);
        return (int) $this->pdo->lastInsertId();
    }

    /**
     * @param array<string, string> $replacements
     * @return array<string, mixed>
     */
    public function generateControlledDocx(
        int $artifactId,
        string $templateKey,
        string $revNo,
        string $effectiveDate,
        string $signOffDate,
        array $replacements,
        int $actorId
    ): array {
        if ($signOffDate > $effectiveDate) {
            throw new RuntimeException('Sign-off date cannot be after Effective Date.', 422);
        }

        $art = $this->findArtifact($artifactId);
        $spec = self::TEMPLATE_SPECS[$templateKey] ?? null;
        if ($spec === null) {
            throw new RuntimeException('Unknown official template key.', 422);
        }

        $destPath = $this->vaultDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.docx';
        $gen = $this->scanner->sanitizeDocx(
            $spec[0],
            $spec[1],
            $spec[2],
            $destPath,
            $replacements,
            (string) $art['unit_code'],
            (string) $art['doc_code'],
            (string) $art['title'],
            $revNo,
            $effectiveDate
        );

        $scan = $this->scanner->scanFile($destPath);
        $status = $scan['passed'] ? 'HYGIENE_PASSED' : 'HYGIENE_BLOCKED';

        return $this->recordRevision(
            $artifactId,
            $revNo,
            $status,
            $destPath,
            $gen['sha256'],
            $gen['size'],
            $scan,
            $signOffDate,
            $actorId
        );
    }

    /**
     * @return array<string, mixed>
     */
    public function ingestUploadedFile(
        int $artifactId,
        string $revNo,
        string $sourceTmpPath,
        string $extension,
        int $actorId
    ): array {
        $this->findArtifact($artifactId);
        $ext = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $extension) ?? '');
        if (!in_array($ext, ['docx', 'xlsx', 'pdf', 'txt'], true)) {
            throw new RuntimeException('Unsupported artifact extension.', 422);
        }
        if (!is_file($sourceTmpPath)) {
            throw new RuntimeException('Uploaded source file missing.', 422);
        }

        $destPath = $this->vaultDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.' . $ext;
        if (!copy($sourceTmpPath, $destPath)) {
            throw new RuntimeException('Failed to store vault file.', 500);
        }

        $hash = hash_file('sha256', $destPath) ?: '';
        $size = (int) (filesize($destPath) ?: 0);
        $scan = $this->scanner->scanFile($destPath);
        $status = $scan['passed'] ? 'HYGIENE_PASSED' : 'HYGIENE_BLOCKED';

        return $this->recordRevision($artifactId, $revNo, $status, $destPath, $hash, $size, $scan, null, $actorId);
    }

    /**
     * @return array<string, mixed>
     */
    public function releasePdf(int $revisionId, string $pdfSourcePath): array
    {
        $stmt = $this->pdo->prepare('SELECT revision_id, artifact_id, revision_no, status FROM artifact_revisions WHERE revision_id = ?');
        $stmt->execute([$revisionId]);
        $rev = $stmt->fetch();
        if (!is_array($rev)) {
            throw new RuntimeException('Artifact revision not found.', 404);
        }
        if ($rev['status'] !== 'HYGIENE_PASSED') {
            throw new RuntimeException('Only HYGIENE_PASSED revisions can be released as PDF.', 422);
        }

        $this->scanner->assertValidPdf($pdfSourcePath);
        $pdfDest = $this->vaultDir . DIRECTORY_SEPARATOR . bin2hex(random_bytes(16)) . '.pdf';
        if (!copy($pdfSourcePath, $pdfDest)) {
            throw new RuntimeException('Failed to lock PDF in vault.', 500);
        }
        $pdfHash = hash_file('sha256', $pdfDest) ?: '';

        $this->pdo->beginTransaction();
        try {
            $arch = $this->pdo->prepare(
                "UPDATE artifact_revisions
                 SET status = 'OBSOLETE', archived_at = UTC_TIMESTAMP()
                 WHERE artifact_id = ? AND status = 'RELEASED_PDF' AND revision_id <> ?"
            );
            $arch->execute([(int) $rev['artifact_id'], $revisionId]);

            $rel = $this->pdo->prepare(
                "UPDATE artifact_revisions SET status = 'RELEASED_PDF', pdf_path = ?, pdf_sha256 = ? WHERE revision_id = ?"
            );
            $rel->execute([$pdfDest, $pdfHash, $revisionId]);
            $this->pdo->commit();
        } catch (Throwable $e) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $e;
        }

        return ['revision_id' => $revisionId, 'status' => 'RELEASED_PDF', 'pdf_sha256' => $pdfHash];
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listArtifacts(?string $masterList = null): array
    {
        if ($masterList !== null && in_array($masterList, ['LST-001', 'LST-002', 'LST-003'], true)) {
            $stmt = $this->pdo->prepare('SELECT * FROM artifacts WHERE master_list_code = ? ORDER BY artifact_id DESC');
            $stmt->execute([$masterList]);
            return $stmt->fetchAll();
        }
        return $this->pdo->query('SELECT * FROM artifacts ORDER BY artifact_id DESC')->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listRevisions(int $artifactId): array
    {
        $stmt = $this->pdo->prepare(
            'SELECT revision_id, artifact_id, revision_no, status, sha256_hash, file_size_bytes, pdf_sha256, hygiene_report_json, sign_off_date, archived_at, created_at
             FROM artifact_revisions WHERE artifact_id = ? ORDER BY revision_id ASC'
        );
        $stmt->execute([$artifactId]);
        return $stmt->fetchAll();
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function listActiveSubmissionArtifacts(?int $applicationId = null): array
    {
        if ($applicationId !== null) {
            $stmt = $this->pdo->prepare(
                "SELECT a.artifact_id, a.master_list_code, a.artifact_class, a.doc_code, a.title, r.revision_id, r.revision_no, r.pdf_sha256
                 FROM artifacts a
                 INNER JOIN artifact_revisions r ON r.artifact_id = a.artifact_id
                 WHERE a.application_id = ? AND r.status = 'RELEASED_PDF'
                 ORDER BY a.master_list_code ASC, a.doc_code ASC"
            );
            $stmt->execute([$applicationId]);
            return $stmt->fetchAll();
        }

        return $this->pdo->query(
            "SELECT a.artifact_id, a.master_list_code, a.artifact_class, a.doc_code, a.title, r.revision_id, r.revision_no, r.pdf_sha256
             FROM artifacts a
             INNER JOIN artifact_revisions r ON r.artifact_id = a.artifact_id
             WHERE r.status = 'RELEASED_PDF'
             ORDER BY a.master_list_code ASC, a.doc_code ASC"
        )->fetchAll();
    }

    /**
     * @return array<string, mixed>
     */
    private function findArtifact(int $artifactId): array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM artifacts WHERE artifact_id = ?');
        $stmt->execute([$artifactId]);
        $row = $stmt->fetch();
        if (!is_array($row)) {
            throw new RuntimeException('Artifact not found.', 404);
        }
        return $row;
    }

    /**
     * @param array<string, mixed> $scan
     * @return array<string, mixed>
     */
    private function recordRevision(
        int $artifactId,
        string $revNo,
        string $status,
        string $sourcePath,
        string $sha256,
        int $size,
        array $scan,
        ?string $signOffDate,
        int $actorId
    ): array {
        $stmt = $this->pdo->prepare(
            'INSERT INTO artifact_revisions
                (artifact_id, revision_no, status, source_path, sha256_hash, file_size_bytes, hygiene_report_json, sign_off_date, created_by_officer_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)'
        );
        $stmt->execute([
            $artifactId,
            trim($revNo),
            $status,
            $sourcePath,
            $sha256,
            $size,
            json_encode($scan, JSON_THROW_ON_ERROR),
            $signOffDate,
            $actorId,
        ]);

        return [
            'revision_id' => (int) $this->pdo->lastInsertId(),
            'status' => $status,
            'sha256_hash' => $sha256,
            'finding_count' => $scan['finding_count'],
        ];
    }
}
