<?php
declare(strict_types=1);

require_once dirname(__DIR__, 2) . '/src/bootstrap.php';

use App\Config\Database;

if (PHP_SAPI !== 'cli') {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Cache-Control: no-store');
}

$env = getenv('APP_ENV') ?: null;

try {
    $pdo = Database::pdo($env);
    $pdo->query('SELECT 1');
    if (PHP_SAPI !== 'cli') {
        http_response_code(200);
    }
    echo json_encode(['status' => 'ok'], JSON_THROW_ON_ERROR);
} catch (Throwable) {
    if (PHP_SAPI !== 'cli') {
        http_response_code(503);
    }
    echo json_encode(['status' => 'unavailable'], JSON_THROW_ON_ERROR);
}
