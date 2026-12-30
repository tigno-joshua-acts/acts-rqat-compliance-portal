<?php

declare(strict_types=1);

namespace App\Domain;

use RuntimeException;
use ZipArchive;

final class InstrumentXlsxExporter
{
    private const PDF_EXPORT_SCRIPT = 'c:\\2026RQAT\\.agents\\skills\\rqat-artifact-and-audit-engine\\scripts\\export_readonly_pdf.ps1';

    /**
     * @param array<string, mixed> $rollup
     * @param list<array<string, mixed>> $rows
     */
    public function exportXlsx(array $rollup, array $rows, string $outPath): string
    {
        $part1Rows = [['Section Code', 'Area / Minimum Requirement', 'Governing Basis', 'PIC', 'Status', 'Severity', 'Documents Required (Drive URL)', 'Observations / Remarks']];
        $part2Rows = [['Section Code', 'Area / Minimum Requirement', 'Governing Basis', 'PIC', 'Status', 'Severity', 'Documents Required (Drive URL)', 'Observations / Remarks']];

        foreach ($rows as $r) {
            $line = [
                (string) ($r['section_code'] ?? ''),
                (string) ($r['title'] ?? ''),
                (string) ($r['governing_basis'] ?? ''),
                (string) ($r['pic_code'] ?? 'UNASSIGNED'),
                (string) ($r['effective_status'] ?? 'PENDING'),
                (string) ($r['severity'] ?? 'NONE'),
                (string) ($r['drive_url'] ?? ''),
                (string) ($r['evidence_notes'] ?? ''),
            ];
            if ((string) ($r['part_type'] ?? '') === 'PART_I') {
                $part1Rows[] = $line;
            } else {
                $part2Rows[] = $line;
            }
        }

        $areas = $rollup['areas'] ?? [];
        $summaryRows = [
            ['ACTS Colleges — CHED Evaluation Instrument Summary', ''],
            ['Program Code', (string) ($rollup['program_code'] ?? '')],
            ['Program Title', (string) ($rollup['program_title'] ?? '')],
            ['Stage', (string) ($rollup['stage'] ?? 'GP')],
            ['Overall Compliance %', (string) ($rollup['overall_pct'] ?? 0) . '%'],
            ['Statutory Blockers %', (string) ($areas['statutory_blockers']['pct'] ?? 0) . '%'],
            ['Part I General %', (string) ($areas['part_1_general']['pct'] ?? 0) . '%'],
            ['Part II Program %', (string) ($areas['part_2_program']['pct'] ?? 0) . '%'],
            ['CAPA Remediation %', (string) ($areas['capa_remediation']['pct'] ?? 0) . '%'],
        ];

        $zip = new ZipArchive();
        if ($zip->open($outPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Unable to create .xlsx archive.', 500);
        }

        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'
            . '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            . '<Default Extension="xml" ContentType="application/xml"/>'
            . '<Override PartName="/xl/workbook.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet1.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet2.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '<Override PartName="/xl/worksheets/sheet3.xml" ContentType="application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml"/>'
            . '</Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="xl/workbook.xml"/>'
            . '</Relationships>');
        $zip->addFromString('xl/workbook.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships">'
            . '<sheets>'
            . '<sheet name="Summary and Area Pct" sheetId="1" r:id="rId1"/>'
            . '<sheet name="Part I General" sheetId="2" r:id="rId2"/>'
            . '<sheet name="Part II Program" sheetId="3" r:id="rId3"/>'
            . '</sheets></workbook>');
        $zip->addFromString('xl/_rels/workbook.xml.rels', '<?xml version="1.0" encoding="UTF-8"?>'
            . '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships">'
            . '<Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet1.xml"/>'
            . '<Relationship Id="rId2" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet2.xml"/>'
            . '<Relationship Id="rId3" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/worksheet" Target="worksheets/sheet3.xml"/>'
            . '</Relationships>');

        $zip->addFromString('xl/worksheets/sheet1.xml', $this->buildSheetXml($summaryRows));
        $zip->addFromString('xl/worksheets/sheet2.xml', $this->buildSheetXml($part1Rows));
        $zip->addFromString('xl/worksheets/sheet3.xml', $this->buildSheetXml($part2Rows));
        $zip->close();

        return $outPath;
    }

    /**
     * @param array<string, mixed> $rollup
     * @param list<array<string, mixed>> $rows
     */
    public function exportPdf(array $rollup, array $rows, string $pdfPath): string
    {
        $xlsxPath = $pdfPath . '.xlsx';
        $this->exportXlsx($rollup, $rows, $xlsxPath);

        $converted = false;
        if (PHP_OS_FAMILY === 'Windows' && is_file(self::PDF_EXPORT_SCRIPT)) {
            $proc = proc_open(
                ['powershell', '-NoProfile', '-ExecutionPolicy', 'Bypass', '-File', self::PDF_EXPORT_SCRIPT, '-InputPath', $xlsxPath, '-OutputPath', $pdfPath],
                [0 => ['file', 'NUL', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes
            );
            if (is_resource($proc)) {
                stream_get_contents($pipes[1]);
                stream_get_contents($pipes[2]);
                fclose($pipes[1]);
                fclose($pipes[2]);
                if (proc_close($proc) === 0 && is_file($pdfPath) && filesize($pdfPath) > 0) {
                    $converted = true;
                }
            }
        }
        if (is_file($xlsxPath)) {
            unlink($xlsxPath);
        }

        if (!$converted) {
            $lines = [
                'ACTS Colleges - CHED Evaluation Instrument (' . ($rollup['program_code'] ?? '') . ')',
                'Overall Compliance: ' . ($rollup['overall_pct'] ?? 0) . '% | Stage: ' . ($rollup['stage'] ?? 'GP'),
            ];
            foreach (array_slice($rows, 0, 28) as $r) {
                $lines[] = substr((string) $r['part_type'] . ' ' . $r['section_code'] . ': ' . $r['effective_status'], 0, 82);
            }
            file_put_contents($pdfPath, $this->buildMinimalPdf($lines));
        }

        return $pdfPath;
    }

    /**
     * @param list<list<string>> $grid
     */
    private function buildSheetXml(array $grid): string
    {
        $rowsXml = '';
        $rIdx = 1;
        foreach ($grid as $row) {
            $cellsXml = '';
            $cIdx = 0;
            foreach ($row as $val) {
                $col = $this->colName($cIdx);
                $escaped = htmlspecialchars($val, ENT_XML1 | ENT_QUOTES, 'UTF-8');
                $cellsXml .= '<c r="' . $col . $rIdx . '" t="inlineStr"><is><t>' . $escaped . '</t></is></c>';
                $cIdx++;
            }
            $rowsXml .= '<row r="' . $rIdx . '">' . $cellsXml . '</row>';
            $rIdx++;
        }
        return '<?xml version="1.0" encoding="UTF-8"?>'
            . '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">'
            . '<sheetData>' . $rowsXml . '</sheetData></worksheet>';
    }

    private function colName(int $index): string
    {
        $letters = '';
        $n = $index + 1;
        while ($n > 0) {
            $rem = ($n - 1) % 26;
            $letters = chr(65 + $rem) . $letters;
            $n = intdiv($n - 1, 26);
        }
        return $letters;
    }

    /**
     * @param list<string> $lines
     */
    private function buildMinimalPdf(array $lines): string
    {
        $stream = "BT\n/F1 10 Tf\n40 760 Td\n14 TL\n";
        foreach ($lines as $i => $line) {
            $safe = str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], preg_replace('/[^\x20-\x7E]/', ' ', $line) ?? '');
            $stream .= ($i === 0 ? '' : 'T* ') . '(' . $safe . ") Tj\n";
        }
        $stream .= "ET\n";

        $objs = [
            "1 0 obj\n<< /Type /Catalog /Pages 2 0 R >>\nendobj\n",
            "2 0 obj\n<< /Type /Pages /Kids [3 0 R] /Count 1 >>\nendobj\n",
            "3 0 obj\n<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Contents 4 0 R /Resources << /Font << /F1 5 0 R >> >> >>\nendobj\n",
            "4 0 obj\n<< /Length " . strlen($stream) . " >>\nstream\n" . $stream . "endstream\nendobj\n",
            "5 0 obj\n<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>\nendobj\n",
        ];

        $pdf = "%PDF-1.4\n";
        $offsets = [0];
        foreach ($objs as $o) {
            $offsets[] = strlen($pdf);
            $pdf .= $o;
        }
        $xrefPos = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objs) + 1) . "\n0000000000 65535 f \n";
        for ($i = 1; $i <= count($objs); $i++) {
            $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
        }
        $pdf .= "trailer\n<< /Size " . (count($objs) + 1) . " /Root 1 0 R >>\nstartxref\n{$xrefPos}\n%%EOF\n";
        return $pdf;
    }
}
