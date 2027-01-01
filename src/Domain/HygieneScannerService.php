<?php
declare(strict_types=1);

namespace App\Domain;

use RuntimeException;

final class HygieneScannerService
{
    public static function engineScriptPath(): string
    {
        return dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.agents' . DIRECTORY_SEPARATOR . 'skills'
            . DIRECTORY_SEPARATOR . 'rqat-artifact-and-audit-engine' . DIRECTORY_SEPARATOR . 'scripts' . DIRECTORY_SEPARATOR . 'rqat_engine.py';
    }

    public static function isEngineAvailable(): bool
    {
        return is_file(self::engineScriptPath());
    }

    public static function isTemplateMasterAvailable(): bool
    {
        return is_file('C:\\Document Templates\\ACTS_ISO_Controlled_Document_Template_Letter_Portrait-v6.docx');
    }

    /**
     * @return array{passed: bool, finding_count: int, findings: list<array<string, mixed>>}
     */
    public function scanFile(string $filePath): array
    {
        if (!is_file($filePath)) {
            throw new RuntimeException('Target file does not exist for hygiene scan.', 404);
        }

        $res = $this->runPython(['audit', '--path', $filePath]);
        $decoded = json_decode($res['stdout'], true);
        if (!is_array($decoded) || !array_key_exists('finding_count', $decoded)) {
            throw new RuntimeException('Hygiene scanner returned invalid output: ' . $res['stderr'], 500);
        }

        return [
            'passed' => (bool) ($decoded['passed'] ?? false),
            'finding_count' => (int) ($decoded['finding_count'] ?? 0),
            'findings' => is_array($decoded['findings'] ?? null) ? $decoded['findings'] : [],
        ];
    }

    /**
     * @param array<string, string> $replacements
     * @return array{output: string, sha256: string, size: int}
     */
    public function sanitizeDocx(
        string $templateFamily,
        string $sizeName,
        string $orientation,
        string $outputPath,
        array $replacements,
        string $unit,
        string $docCode,
        string $title,
        string $revNo,
        string $effectiveDate
    ): array {
        $inputPath = tempnam(sys_get_temp_dir(), 'rqat_gen_');
        if ($inputPath === false) {
            throw new RuntimeException('Unable to create temporary input JSON.', 500);
        }
        $payload = array_merge([
            'doc_code' => $docCode,
            'title' => $title,
            'unit' => $unit,
            'rev' => $revNo,
            'effective_date' => $effectiveDate,
        ], $replacements);

        file_put_contents($inputPath, json_encode($payload, JSON_THROW_ON_ERROR));
        try {
            $res = $this->runPython([
                'generate',
                '--template', $templateFamily,
                '--size', $sizeName,
                '--orientation', $orientation,
                '--input', $inputPath,
                '--out', $outputPath,
            ]);
        } finally {
            if (is_file($inputPath)) {
                unlink($inputPath);
            }
        }

        if ($res['exit'] !== 0 || !is_file($outputPath)) {
            throw new RuntimeException('Template generation failed: ' . ($res['stderr'] !== '' ? $res['stderr'] : $res['stdout']), 500);
        }

        $hash = hash_file('sha256', $outputPath);
        $size = filesize($outputPath);
        if ($hash === false || $size === false || $size <= 0) {
            throw new RuntimeException('Generated .docx is empty or unreadable.', 500);
        }

        return ['output' => $outputPath, 'sha256' => $hash, 'size' => $size];
    }

    public function assertValidPdf(string $pdfPath): int
    {
        if (!is_file($pdfPath)) {
            throw new RuntimeException('Invalid or 0-byte PDF file.', 422);
        }
        $size = filesize($pdfPath);
        $fh = fopen($pdfPath, 'rb');
        $magic = $fh !== false ? fread($fh, 5) : '';
        if ($fh !== false) {
            fclose($fh);
        }
        if ($size === false || $size <= 0 || $magic !== '%PDF-') {
            throw new RuntimeException('Invalid or 0-byte PDF file.', 422);
        }
        return $size;
    }

    /**
     * @param list<string> $args
     * @return array{exit: int, stdout: string, stderr: string}
     */
    private function runPython(array $args): array
    {
        $py = PHP_OS_FAMILY === 'Windows' ? 'python' : 'python3';
        $cmd = array_merge([$py, self::engineScriptPath()], $args);
        $devNull = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $proc = proc_open(
            $cmd,
            [0 => ['file', $devNull, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );
        if (!is_resource($proc)) {
            throw new RuntimeException('Unable to launch Python hygiene engine.', 500);
        }
        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $exit = proc_close($proc);

        return ['exit' => $exit, 'stdout' => trim($stdout), 'stderr' => trim($stderr)];
    }
}
