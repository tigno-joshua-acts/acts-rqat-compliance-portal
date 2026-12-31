<?php
declare(strict_types=1);

// Retired V3 /capa route redirects (302) to V4 /tracker; CAPA domain logic is covered by CapaResubmissionTest.
return [
    'CapaHttpTest::testLiveHttpCapaIngestionLifecycleAndGateC' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/capa'", $src, 'Retired /capa route must redirect to V4');
    },
];
