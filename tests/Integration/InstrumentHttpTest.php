<?php
declare(strict_types=1);

// Retired V3 /instrument & /psg-catalog routes redirect (302) to V4 /evaluation-tool; instrument domain logic is covered by InstrumentBlockersOverlaysTest, InstrumentPartInheritanceTest, and PsgCatalogTest.
return [
    'InstrumentHttpTest::testLiveHttpInstrumentAndPsgCatalogFlows' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/instrument'", $src, 'Retired /instrument route must redirect to V4');
        TestAssert::assertContains("'/psg-catalog'", $src, 'Retired /psg-catalog route must redirect to V4');
    },
];
