<?php
declare(strict_types=1);

namespace App\Config;

require_once dirname(__DIR__) . '/src/bootstrap.php';

use PDO;
use RuntimeException;

if (!class_exists(Migrator::class, false)) {
    final class Migrator
    {
        /**
         * @return list<string>
         */
        public static function migrate(PDO $pdo, string $migrationsDir): array
        {
            $pdo->exec(
                'CREATE TABLE IF NOT EXISTS schema_migrations (
                    version_name VARCHAR(190) NOT NULL PRIMARY KEY,
                    checksum_sha256 CHAR(64) NOT NULL,
                    applied_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
            );

            $existing = [];
            $rows = $pdo->query('SELECT version_name, checksum_sha256 FROM schema_migrations')->fetchAll();
            foreach ($rows as $row) {
                $existing[(string) $row['version_name']] = (string) $row['checksum_sha256'];
            }

            $files = glob($migrationsDir . DIRECTORY_SEPARATOR . '*.sql') ?: [];
            sort($files, SORT_STRING);

            $applied = [];
            foreach ($files as $file) {
                $name = basename($file);
                $sql = file_get_contents($file);
                if ($sql === false) {
                    throw new RuntimeException('Unable to read migration file: ' . $name);
                }
                $lfSql = str_replace("\r\n", "\n", $sql);
                $crlfSql = str_replace("\n", "\r\n", $lfSql);
                $rawHash = hash('sha256', $sql);
                $lfHash = hash('sha256', $lfSql);
                $crlfHash = hash('sha256', $crlfSql);

                if (isset($existing[$name])) {
                    $recorded = $existing[$name];
                    if (!hash_equals($recorded, $rawHash) && !hash_equals($recorded, $lfHash) && !hash_equals($recorded, $crlfHash)) {
                        throw new RuntimeException('Checksum drift detected for migration: ' . $name);
                    }
                    continue;
                }

                foreach (self::splitSqlStatements($sql) as $stmtSql) {
                    $pdo->exec($stmtSql);
                }

                $ins = $pdo->prepare('INSERT INTO schema_migrations (version_name, checksum_sha256) VALUES (?, ?)');
                $ins->execute([$name, $lfHash]);
                $applied[] = $name;
            }

            return $applied;
        }

        /**
         * @return list<string>
         */
        private static function splitSqlStatements(string $sql): array
        {
            $lines = preg_split('/\R/', $sql) ?: [];
            $cleanLines = [];
            foreach ($lines as $line) {
                $trimmed = ltrim($line);
                if (str_starts_with($trimmed, '--')) {
                    continue;
                }
                $cleanLines[] = $line;
            }
            $cleaned = implode("\n", $cleanLines);
            $parts = explode(';', $cleaned);
            $statements = [];
            foreach ($parts as $part) {
                $trimmed = trim($part);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
            }
            return $statements;
        }
    }
}

if ((PHP_SAPI === 'cli' || (PHP_SAPI === 'cgi-fcgi' && empty($_SERVER['REQUEST_METHOD']))) && realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === realpath(__FILE__)) {
    $env = 'dev';
    $reset = false;
    foreach ($argv ?? [] as $arg) {
        if (str_starts_with($arg, '--env=')) {
            $env = substr($arg, 6);
        } elseif (stripos($arg, 'ENV=') === 0) {
            $env = substr($arg, 4);
        } elseif ($arg === '--reset') {
            $reset = true;
        }
    }

    if ($reset && $env !== 'test') {
        fwrite(STDERR, "--reset is restricted to --env=test\n");
        exit(1);
    }

    Database::ensureDatabase($env);
    $pdo = Database::pdo($env);
    if ($reset) {
        $dbName = Database::databaseName($env);
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        $tables = $pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN);
        foreach ($tables as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    $applied = Migrator::migrate($pdo, dirname(__DIR__) . DIRECTORY_SEPARATOR . 'sql' . DIRECTORY_SEPARATOR . 'migrations');
    echo json_encode(['env' => $env, 'applied' => $applied], JSON_PRETTY_PRINT) . "\n";
}
