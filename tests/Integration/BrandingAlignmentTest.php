<?php

declare(strict_types=1);

use App\Domain\HygieneScannerService;
use App\Http\LayoutView;

return [
    'BrandingAlignmentTest::testActsSealFaviconHeaderAndPaletteTokens' => static function (): void {
        $root = dirname(__DIR__, 2);
        $sealPath = $root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'acts-seal.png';
        TestAssert::assertTrue(is_file($sealPath) && filesize($sealPath) > 0, 'ACTS official seal asset must exist');

        $html = LayoutView::render('Sign In', '<div class="card">Login</div>');
        TestAssert::assertContains('<link rel="icon" type="image/png" href="/assets/acts-seal.png">', $html);
        TestAssert::assertContains('src="/assets/acts-seal.png"', $html);
        TestAssert::assertContains('Asian Christian Technological School and Colleges, Inc.', $html);
        TestAssert::assertContains('Est. 2008', $html);

        $css = (string) file_get_contents($root . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'assets' . DIRECTORY_SEPARATOR . 'app.css');
        TestAssert::assertContains('--acts-royal: #004684;', $css);
        TestAssert::assertContains('--acts-sky: #0088ce;', $css);
        TestAssert::assertContains('.brand-seal', $css);
    },

    'BrandingAlignmentTest::testControlledDocxLetterheadAndCoverPageSealAlignment' => static function (): void {
        if (!HygieneScannerService::isEngineAvailable() || !HygieneScannerService::isTemplateMasterAvailable()) {
            return;
        }
        $scanner = new HygieneScannerService();
        $tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'rqat_brand_docx_' . bin2hex(random_bytes(4));
        mkdir($tmpDir, 0777, true);
        $fm001 = $tmpDir . DIRECTORY_SEPARATOR . 'fm001.docx';
        $fm002 = $tmpDir . DIRECTORY_SEPARATOR . 'fm002.docx';

        try {
            foreach ([['ACTS-QA-FM-001', $fm001, 'ACTS-QA-MAN-001', 'Quality Manual'], ['ACTS-QA-FM-002', $fm002, 'ACTS-2026-LTR-009', 'CHED Compliance Cover Letter']] as [$tpl, $out, $code, $title]) {
                $gen = $scanner->sanitizeDocx(
                    $tpl,
                    'letter',
                    'portrait',
                    $out,
                    ['[SCHOOL NAME]' => 'Asian Christian Technological School and Colleges, Inc.'],
                    'QA',
                    $code,
                    $title,
                    '00',
                    '2026-12-31'
                );
                TestAssert::assertTrue($gen['size'] > 0, "{$tpl} generated .docx must be non-empty");

                $scan = $scanner->scanFile($out);
                TestAssert::assertTrue($scan['passed'], "{$tpl} must pass rqat_engine.py audit");
                TestAssert::assertSame(0, $scan['finding_count'], "{$tpl} must have zero audit findings");

                $zip = new ZipArchive();
                TestAssert::assertSame(true, $zip->open($out), "{$tpl} .docx must open as valid ZIP");
                $hasMediaImage = false;
                $xmlText = '';
                for ($i = 0; $i < $zip->numFiles; $i++) {
                    $name = (string) $zip->getNameIndex($i);
                    if (str_starts_with($name, 'word/media/') && strlen((string) $zip->getFromIndex($i)) > 0) {
                        $hasMediaImage = true;
                    }
                    if ($name === 'word/document.xml' || str_starts_with($name, 'word/header')) {
                        $xmlText .= (string) $zip->getFromIndex($i);
                    }
                }
                $zip->close();

                TestAssert::assertTrue($hasMediaImage, "{$tpl} must embed official ACTS seal/logo media");
                TestAssert::assertTrue(
                    stripos($xmlText, 'Asian Christian Technological School') !== false,
                    "{$tpl} must contain Asian Christian Technological School branding"
                );
            }
        } finally {
            if (file_exists($fm001)) {
                unlink($fm001);
            }
            if (file_exists($fm002)) {
                unlink($fm002);
            }
            if (is_dir($tmpDir)) {
                rmdir($tmpDir);
            }
        }
    },
];
