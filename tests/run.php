<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Database;
use App\Config\Env;

final class TestAssert
{
    public static int $assertions = 0;

    public static function assertTrue(bool $cond, string $message = 'Expected true'): void
    {
        self::$assertions++;
        if (!$cond) {
            throw new RuntimeException($message);
        }
    }

    public static function assertFalse(bool $cond, string $message = 'Expected false'): void
    {
        self::assertTrue(!$cond, $message);
    }

    public static function assertSame(mixed $expected, mixed $actual, string $message = ''): void
    {
        self::$assertions++;
        if ($expected !== $actual) {
            $detail = $message !== '' ? $message . ': ' : '';
            throw new RuntimeException(
                $detail . 'Expected ' . var_export($expected, true) . ', got ' . var_export($actual, true)
            );
        }
    }

    public static function assertContains(string $needle, string $haystack, string $message = ''): void
    {
        self::$assertions++;
        if (!str_contains($haystack, $needle)) {
            $detail = $message !== '' ? $message . ': ' : '';
            throw new RuntimeException($detail . 'Expected string to contain ' . $needle);
        }
    }

    /**
     * @param class-string<Throwable> $expectedClass
     */
    public static function assertThrows(string $expectedClass, callable $fn, ?string $expectedMsgPart = null): Throwable
    {
        self::$assertions++;
        try {
            $fn();
        } catch (Throwable $e) {
            if (!($e instanceof $expectedClass)) {
                throw new RuntimeException(
                    'Expected ' . $expectedClass . ', got ' . $e::class . ': ' . $e->getMessage()
                );
            }
            if ($expectedMsgPart !== null && !str_contains($e->getMessage(), $expectedMsgPart)) {
                throw new RuntimeException(
                    'Exception message "' . $e->getMessage() . '" did not contain "' . $expectedMsgPart . '"'
                );
            }
            return $e;
        }
        throw new RuntimeException('Expected exception ' . $expectedClass . ' was not thrown');
    }
}

$filter = null;
foreach ($argv ?? [] as $i => $arg) {
    if ($arg === '--filter' && isset($argv[$i + 1])) {
        $filter = $argv[$i + 1];
    }
}

$tests = [];

$tests['BootstrapHealthTest::testEnvAndDatabaseConnection'] = static function (): void {
    Env::reset();
    $vars = Env::load('test');
    TestAssert::assertSame('actscolleges_rqat_test', Database::databaseName('test'));
    TestAssert::assertTrue(strlen($vars['APP_ENCRYPTION_KEY'] ?? '') === 64, 'APP_ENCRYPTION_KEY must be 64 hex chars');
    Database::ensureDatabase('test');
    $val = Database::pdo('test')->query('SELECT 1')->fetchColumn();
    TestAssert::assertSame(1, (int) $val);
};

$tests['BootstrapHealthTest::testHealthProbeZeroLeakOnSuccessAndFailure'] = static function (): void {
    $healthPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'public' . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'health.php';
    $runPhp = static function (array $envOverrides) use ($healthPath): string {
        $desc = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $env = array_merge($_ENV, getenv(), $envOverrides);
        $proc = proc_open(['D:\\xampp\\php\\php.exe', $healthPath], $desc, $pipes, null, $env);
        TestAssert::assertTrue(is_resource($proc), 'proc_open must launch php');
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
        return trim((string) $out);
    };

    $outOk = $runPhp(['APP_ENV' => 'test']);
    TestAssert::assertSame('{"status":"ok"}', $outOk);

    $outFail = $runPhp(['APP_ENV' => 'test', 'DB_PORT' => '39999']);
    TestAssert::assertSame('{"status":"unavailable"}', $outFail);
    TestAssert::assertFalse(str_contains($outFail, 'SQLSTATE'), 'Health failure must not leak SQLSTATE');
};

foreach (['Unit', 'Integration', 'Sanity'] as $tier) {
    foreach (glob(__DIR__ . '/' . $tier . '/*Test.php') ?: [] as $testFile) {
        $loaded = require $testFile;
        if (is_array($loaded)) {
            foreach ($loaded as $name => $fn) {
                $tests[$name] = $fn;
            }
        }
    }
}

$passed = 0;
$failed = 0;
foreach ($tests as $name => $fn) {
    if ($filter !== null && !str_contains($name, $filter)) {
        continue;
    }
    try {
        $fn();
        $passed++;
        echo "[PASS] $name\n";
    } catch (Throwable $e) {
        $failed++;
        echo "[FAIL] $name -> {$e->getMessage()} ({$e->getFile()}:{$e->getLine()})\n";
    }
}

echo sprintf("\nSummary: %d passed, %d failed, %d assertions\n", $passed, $failed, TestAssert::$assertions);
exit($failed > 0 ? 1 : 0);
