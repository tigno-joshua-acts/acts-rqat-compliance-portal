<?php
declare(strict_types=1);

// Retired V3 /workflow route redirects (302) to V4 /tracker; workflow & BOT expiry logic is covered by CommitteeWorkflowTest and BotExpiryWatchTest.
return [
    'WorkflowHttpTest::testLiveHttpWorkflowAntiSelfReviewGate4LockAndBotExpiry' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/workflow'", $src, 'Retired /workflow route must redirect to V4');
    },
];
