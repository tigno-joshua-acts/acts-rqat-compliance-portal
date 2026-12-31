<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/migrate.php';

use App\Config\Database;
use App\Config\Migrator;
use App\Domain\V4MigrationService;

if ((PHP_SAPI === 'cli' || (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD']))) && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    $pdo = Database::pdo();
    $applied = Migrator::migrate($pdo, dirname(__DIR__) . '/sql/migrations');
    $stats = (new V4MigrationService($pdo))->backfill();
    echo json_encode(['migrations_applied' => $applied, 'backfill' => $stats], JSON_PRETTY_PRINT) . PHP_EOL;
}
