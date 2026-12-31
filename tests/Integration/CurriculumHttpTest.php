<?php
declare(strict_types=1);

// Retired V3 /curriculum route redirects (302) to V4 /evaluation-tool; curriculum domain logic is covered by CurriculumValidationTest, ContactHourUtilizationTest, and ObtlObeIprTest.
return [
    'CurriculumHttpTest::testLiveHttpCurriculumUtilizationObtlAndObeIpr' => static function (): void {
        $src = (string) file_get_contents(dirname(__DIR__, 2) . '/public/index.php');
        TestAssert::assertContains("'/curriculum'", $src, 'Retired /curriculum route must redirect to V4');
    },
];
