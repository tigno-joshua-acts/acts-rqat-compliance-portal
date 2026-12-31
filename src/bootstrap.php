<?php
declare(strict_types=1);

namespace App\Config;

@ini_set('display_errors', '0');
@ini_set('display_startup_errors', '0');
@ini_set('log_errors', '1');

use InvalidArgumentException;
use PDO;

spl_autoload_register(static function (string $class): void {
    $prefix = 'App\\';
    if (!str_starts_with($class, $prefix)) {
        return;
    }
    $relative = str_replace('\\', DIRECTORY_SEPARATOR, substr($class, strlen($prefix)));
    $file = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $relative . '.php';
    if (is_file($file)) {
        require_once $file;
    }
});

final class Env
{
    /** @var array<string, string> */
    private static array $vars = [];
    /** @var array<string, string> */
    private static array $overrides = [];
    private static bool $loaded = false;
    private static ?string $loadedEnv = null;

    /**
     * @param array<string, string> $overrides
     */
    public static function override(array $overrides): void
    {
        self::$overrides = array_merge(self::$overrides, $overrides);
        self::$vars = array_merge(self::$vars, $overrides);
        self::$loaded = true;
    }

    public static function reset(): void
    {
        self::$vars = [];
        self::$overrides = [];
        self::$loaded = false;
        self::$loadedEnv = null;
    }

    /**
     * @return array<string, string>
     */
    public static function load(?string $env = null, ?string $baseDir = null): array
    {
        $resolvedEnv = $env ?? (getenv('APP_ENV') ?: 'dev');
        if (self::$loaded && self::$loadedEnv === $resolvedEnv) {
            return self::$vars;
        }

        $root = $baseDir ?? dirname(__DIR__);
        $home = getenv('USERPROFILE') ?: (getenv('HOME') ?: '');
        $candidates = [];
        if ($home !== '') {
            $candidates[] = $home . DIRECTORY_SEPARATOR . 'secrets' . DIRECTORY_SEPARATOR . 'rqat' . DIRECTORY_SEPARATOR . '.env.' . $resolvedEnv;
        }
        $candidates[] = $root . DIRECTORY_SEPARATOR . '.env.' . $resolvedEnv;
        $candidates[] = $root . DIRECTORY_SEPARATOR . '.env';

        $parsed = [];
        foreach ($candidates as $path) {
            if (is_file($path)) {
                $parsed = self::parseEnvFile($path);
                break;
            }
        }

        self::$vars = array_merge($parsed, self::$overrides);
        self::$vars['APP_ENV'] = $resolvedEnv;
        self::$loaded = true;
        self::$loadedEnv = $resolvedEnv;
        return self::$vars;
    }

    public static function get(string $key, ?string $default = null): string
    {
        if (!self::$loaded) {
            self::load();
        }
        if (array_key_exists($key, self::$overrides)) {
            return self::$overrides[$key];
        }
        $osVal = getenv($key);
        if ($osVal !== false) {
            return $osVal;
        }
        if (array_key_exists($key, self::$vars)) {
            return self::$vars[$key];
        }
        if ($default !== null) {
            return $default;
        }
        throw new InvalidArgumentException('Missing required configuration key: ' . $key);
    }

    /**
     * @return array<string, string>
     */
    private static function parseEnvFile(string $path): array
    {
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return [];
        }
        $result = [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if (
                strlen($val) >= 2 &&
                (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                 ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            $result[$key] = $val;
        }
        return $result;
    }
}

final class Database
{
    public static function databaseName(?string $env = null): string
    {
        $resolvedEnv = $env ?? Env::get('APP_ENV', 'dev');
        $key = match ($resolvedEnv) {
            'test' => 'DB_NAME_TEST',
            'tst' => 'DB_NAME_TST',
            'prod' => 'DB_NAME_PROD',
            default => 'DB_NAME_DEV',
        };
        $default = match ($resolvedEnv) {
            'test' => 'actscolleges_rqat_test',
            'tst' => 'actscolleges_rqat_tst',
            'prod' => 'actscolleges_rqat_prod',
            default => 'actscolleges_rqat_dev',
        };
        $dbName = Env::get($key, $default);
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $dbName)) {
            throw new InvalidArgumentException('Invalid database identifier.');
        }
        return $dbName;
    }

    public static function pdo(?string $env = null, bool $withDb = true): PDO
    {
        Env::load($env);
        $host = Env::get('DB_HOST', '127.0.0.1');
        $port = Env::get('DB_PORT', '3306');
        $user = Env::get('DB_USER', 'root');
        $pass = Env::get('DB_PASS', '');
        $dsn = 'mysql:host=' . $host . ';port=' . $port . ';charset=utf8mb4';
        if ($withDb) {
            $dsn .= ';dbname=' . self::databaseName($env);
        }
        return new PDO($dsn, $user, $pass, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function ensureDatabase(?string $env = null): void
    {
        $dbName = self::databaseName($env);
        $pdo = self::pdo($env, false);
        $pdo->exec(
            'CREATE DATABASE IF NOT EXISTS `' . $dbName . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci'
        );
    }
}
