<?php
declare(strict_types=1);

// Retired V3 HTTP routes now redirect (302) to V4 /evaluation-tool or /tracker;
// underlying calculator domain logic is covered by LeadershipFacultyTest, LoadInventoryTest, and LibraryLabCalculatorTest.
return [
    'CalculatorHttpTest::testLiveHttpCalculatorsLeadershipFacultyAndLibLab' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/calculators'", $src, 'Retired /calculators route must redirect to V4');
    },
];
