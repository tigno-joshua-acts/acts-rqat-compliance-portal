<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';
require_once __DIR__ . '/migrate.php';

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\V4MigrationService;

if ((PHP_SAPI === 'cli' || (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD']))) && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === realpath(__FILE__)) {
    try {
        $env = getenv('APP_ENV') ?: null;
        foreach ($argv ?? [] as $arg) {
            if (str_starts_with((string) $arg, '--env=')) {
                $env = substr((string) $arg, 6);
            }
        }
        Env::load($env);
        $pdo = Database::pdo($env);
        $applied = Migrator::migrate($pdo, dirname(__DIR__) . '/sql/migrations');
        $svc = new V4MigrationService($pdo);
        $streamlinedFixture = __DIR__ . DIRECTORY_SEPARATOR . 'fixtures' . DIRECTORY_SEPARATOR . 'v4_streamlined_seed.json.gz';
        $streamlined = $svc->seedStreamlinedBaseline($streamlinedFixture);
        $stats = $svc->backfill();
        echo json_encode(['env' => $env, 'migrations_applied' => $applied, 'streamlined_seed' => $streamlined, 'backfill' => $stats], JSON_PRETTY_PRINT) . PHP_EOL;
    } catch (\Throwable $e) {
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_PRETTY_PRINT) . PHP_EOL;
        exit(1);
    }
}
