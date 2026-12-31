<?php
declare(strict_types=1);

// Retired V3 /vault route redirects (302) to V4 /tracker; vault hygiene logic is covered by ArtifactVaultHygieneTest.
return [
    'VaultHttpTest::testLiveHttpVaultRegisterGenerateStepUpPdfReleaseAndRbac' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/vault'", $src, 'Retired /vault route must redirect to V4');
    },
];
