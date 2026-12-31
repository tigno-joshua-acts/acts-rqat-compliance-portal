<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;
use App\Domain\GDriveSyncService;

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

$env = 'dev';
foreach ($argv ?? [] as $arg) {
    if (str_starts_with($arg, '--env=')) {
        $env = substr($arg, 6);
    }
}

Env::load($env);
$pdo = Database::pdo($env);
$sync = new GDriveSyncService($pdo);
$res = $sync->syncIncremental();
echo json_encode($res, JSON_PRETTY_PRINT) . "\n";
exit($res['ok'] ? 0 : 1);
