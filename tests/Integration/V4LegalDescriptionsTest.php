<?php
declare(strict_types=1);

use App\Config\Database;
use App\Domain\V4MigrationService;

return [
    'V4LegalDescriptionsTest::testAllLegalAndAgreementDeliverablesHaveExplicitDescriptions' => static function (): void {
        $pdo = Database::pdo('test');
        (new V4MigrationService($pdo))->backfill();

        $rows = $pdo->query(
            'SELECT doc_code, required_artifact, requirement_description
             FROM v3_deliverables
             WHERE archived_at IS NULL'
        )->fetchAll(PDO::FETCH_ASSOC);

        TestAssert::assertTrue(count($rows) >= 80, 'Must evaluate all active streamlined deliverables');
        foreach ($rows as $r) {
            $desc = trim((string) ($r['requirement_description'] ?? ''));
            TestAssert::assertTrue(
                mb_strlen($desc) >= 30,
                'Missing or too-short requirement_description for ' . (string) $r['doc_code'] . ' (' . (string) $r['required_artifact'] . ')'
            );
        }
    },
];
