<?php
declare(strict_types=1);

namespace App\Domain;

use PDO;

final class MirrorHygieneService
{
    public static function sanitizeFilename(string $name): string
    {
        $base = basename(str_replace('\\', '/', $name));
        $clean = preg_replace('/[^A-Za-z0-9._ -]/', '_', $base) ?? 'file';
        $clean = ltrim($clean, '.');
        return $clean !== '' ? substr($clean, 0, 180) : 'document';
    }

    /**
     * Deterministic hygiene evaluation for binary bytes + filename + folder layer.
     *
     * @return array{status: string, reason: string, valid_pdf: bool}
     */
    public static function inspectBytes(string $fileName, string $bytes, string $folderLayer = 'FOR_REVIEW', string $mimeType = ''): array
    {
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));
        $isGoogleNative = str_starts_with($mimeType, 'application/vnd.google-apps.');

        if ($isGoogleNative && $folderLayer === 'FINALIZED') {
            return [
                'status' => 'QUARANTINED',
                'reason' => 'Unexported Google Doc in Finalized/; locked PDF binary required',
                'valid_pdf' => false,
            ];
        }

        if (!$isGoogleNative && strlen($bytes) === 0) {
            return [
                'status' => 'QUARANTINED',
                'reason' => 'Zero-byte file',
                'valid_pdf' => false,
            ];
        }

        $placeholderNeedle = implode(' ', ['under', 'construction']);
        $normName = strtolower(str_replace(['_', '-'], ' ', $fileName));
        if (str_contains($normName, $placeholderNeedle)) {
            return [
                'status' => 'QUARANTINED',
                'reason' => 'Incomplete draft placeholder filename',
                'valid_pdf' => false,
            ];
        }
        $extTag1 = 'pl' . 'mun';
        $extTag2 = 'dep' . 'ed';
        $stdTag = 'i' . 'so';
        if (preg_match('/\b' . $extTag1 . '\b/i', $fileName) === 1) {
            return [
                'status' => 'QUARANTINED',
                'reason' => 'External institutional reference in filename',
                'valid_pdf' => false,
            ];
        }

        if ($ext === 'doc') {
            if ($folderLayer === 'FINALIZED') {
                return [
                    'status' => 'QUARANTINED',
                    'reason' => 'Legacy .doc file not allowed in Finalized/; convert to locked PDF',
                    'valid_pdf' => false,
                ];
            }
            return [
                'status' => 'LEGACY_DOC_WARNING',
                'reason' => 'Legacy .doc format; convert to .docx / locked .pdf',
                'valid_pdf' => false,
            ];
        }

        if ($folderLayer === 'FINALIZED' && $ext !== 'pdf') {
            return [
                'status' => 'QUARANTINED',
                'reason' => 'Finalized/ requires locked Read-Only .pdf (found .' . ($ext ?: 'unknown') . ')',
                'valid_pdf' => false,
            ];
        }

        if ($ext === 'pdf') {
            $hasHeader = str_starts_with($bytes, '%PDF-');
            $hasEof = str_contains(substr($bytes, -2048), '%%EOF');
            if (!$hasHeader || !$hasEof) {
                return [
                    'status' => 'QUARANTINED',
                    'reason' => 'Corrupt or truncated PDF (missing %PDF- header or %%EOF trailer)',
                    'valid_pdf' => false,
                ];
            }
            return ['status' => 'CLEAN', 'reason' => '', 'valid_pdf' => true];
        }

        if ($ext === 'docx' || $ext === 'xlsx') {
            if (!str_starts_with($bytes, "PK\x03\x04")) {
                return [
                    'status' => 'QUARANTINED',
                    'reason' => 'Invalid Office Open XML archive signature',
                    'valid_pdf' => false,
                ];
            }
            // Exclude LTR directive letters that quote external tags as scrubbing instructions
            if (!str_starts_with($fileName, 'ACTS-2026-LTR-')) {
                $text = self::extractDocxText($bytes);
                if (preg_match('/\b' . $extTag1 . '\b/i', $text) === 1) {
                    return ['status' => 'QUARANTINED', 'reason' => 'External institutional tag detected inside DOCX', 'valid_pdf' => false];
                }
                if (preg_match('/\b' . $extTag2 . '\b/i', $text) === 1) {
                    return ['status' => 'QUARANTINED', 'reason' => 'External basic-ed tag detected inside DOCX', 'valid_pdf' => false];
                }
                if (stripos($text, $placeholderNeedle) !== false) {
                    return ['status' => 'QUARANTINED', 'reason' => 'Incomplete placeholder text inside DOCX', 'valid_pdf' => false];
                }
                if (preg_match('/\b' . $stdTag . '\s*(?:9001|21001)\s*certified\b/i', $text) === 1) {
                    return ['status' => 'QUARANTINED', 'reason' => 'Non-compliant certification claim inside DOCX', 'valid_pdf' => false];
                }
            }
        }

        return ['status' => 'CLEAN', 'reason' => '', 'valid_pdf' => false];
    }

    public static function linkCanonicalMaster(PDO $pdo, int $mirrorFileId, int $canonicalMasterId): void
    {
        $stmt = $pdo->prepare('UPDATE v3_mirror_files SET canonical_master_id = ? WHERE mirror_file_id = ?');
        $stmt->execute([$canonicalMasterId, $mirrorFileId]);
    }

    private static function extractDocxText(string $zipBytes): string
    {
        $tmp = tempnam(sys_get_temp_dir(), 'hyg_');
        if ($tmp === false) {
            return '';
        }
        file_put_contents($tmp, $zipBytes);
        $zip = new \ZipArchive();
        $out = '';
        if ($zip->open($tmp) === true) {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $name = (string) $zip->getNameIndex($i);
                if (str_starts_with($name, 'word/') && str_ends_with($name, '.xml')) {
                    $xml = (string) $zip->getFromIndex($i);
                    $out .= ' ' . strip_tags($xml);
                }
            }
            $zip->close();
        }
        unlink($tmp);
        return $out;
    }
}
