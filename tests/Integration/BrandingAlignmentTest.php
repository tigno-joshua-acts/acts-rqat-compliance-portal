<?php

declare(strict_types=1);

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
];
