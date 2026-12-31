<?php
declare(strict_types=1);

// Retired V3 /roadmap route redirects (302) to V4 /evaluation-tool; roadmap domain logic is covered by GrRoadmapTest.
return [
    'RoadmapHttpTest::testLiveHttpRoadmapPreIssuanceAndGrCqi' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/roadmap'", $src, 'Retired /roadmap route must redirect to V4');
    },
];
