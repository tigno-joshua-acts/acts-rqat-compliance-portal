<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\RosterRepository;
use App\Domain\Seeder;
use App\Security\AuthService;
use App\Security\CryptoService;
use App\Security\HttpGuard;
use App\Security\RateLimiter;
use App\Security\SessionManager;
use App\Security\TotpService;

return [
    'SessionRbacTest::testSessionExpiryCsrfHeadersStepUpAndEightRoleRbac' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::load('test');
        $pdo = Database::pdo('test');
        $dbName = Database::databaseName('test');
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($pdo->query('SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ' . $pdo->quote($dbName))->fetchAll(PDO::FETCH_COLUMN) as $t) {
            $pdo->exec('DROP TABLE IF EXISTS `' . str_replace('`', '', (string) $t) . '`');
        }
        $pdo->exec('SET FOREIGN_KEY_CHECKS = 1');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        $seed = Seeder::seed(
            $pdo,
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\acts_profile.json',
            'c:\\2026RQAT\\.agents\\skills\\ched-rqat-baseline\\references\\psg_catalog.json',
            'tigno.joshua.acts@gmail.com'
        );

        $crypto = new CryptoService(Env::get('APP_ENCRYPTION_KEY'));
        $totp = new TotpService();
        $auth = new AuthService($pdo, $crypto, $totp, new RateLimiter($pdo));
        $sessions = new SessionManager($pdo);
        $repo = new RosterRepository($pdo);

        $tigno = $repo->findOfficerByName('TIGNO, JOSHUA');
        TestAssert::assertTrue($tigno !== null);
        $oid = (int) $tigno['officer_id'];

        $now = 1767100000;
        $created = $sessions->create($oid, '127.0.0.1', 'UnitTest/1.0', $now);
        $sess = $sessions->validateAndTouch($created['plain_token'], $now + 60);
        TestAssert::assertTrue($sess !== null);
        TestAssert::assertSame($oid, HttpGuard::authenticatedOfficerId($sess));

        // Security headers + cookie flags
        $headers = HttpGuard::securityHeaders();
        TestAssert::assertContains("default-src 'self'", $headers['Content-Security-Policy']);
        TestAssert::assertSame('DENY', $headers['X-Frame-Options']);
        $cookieOpts = SessionManager::cookieOptions(true);
        TestAssert::assertTrue($cookieOpts['httponly'] && $cookieOpts['secure'] && $cookieOpts['samesite'] === 'Lax');

        // CSRF guard
        HttpGuard::requireCsrf($sess, $sess['csrf_token']);
        $csrfErr = TestAssert::assertThrows(RuntimeException::class, static function () use ($sess): void {
            HttpGuard::requireCsrf($sess, 'bad-csrf');
        });
        TestAssert::assertSame(403, $csrfErr->getCode());

        // Step-up guard: fresh within 300s, fails at 301s, passes after re-mark
        HttpGuard::requireFreshStepUp($sess, 300);
        $staleSess = $sessions->validateAndTouch($created['plain_token'], $now + 305);
        TestAssert::assertTrue($staleSess !== null);
        TestAssert::assertThrows(RuntimeException::class, static function () use ($staleSess): void {
            HttpGuard::requireFreshStepUp($staleSess, 300);
        }, 'STEP_UP_REQUIRED');
        $sessions->markStepUpVerified($staleSess['session_id'], $now + 305);
        $refreshed = $sessions->validateAndTouch($created['plain_token'], $now + 310);
        TestAssert::assertTrue($refreshed !== null);
        HttpGuard::requireFreshStepUp($refreshed, 300);

        // Idle expiry (>1800s) and hard absolute expiry (>28800s)
        $created2 = $sessions->create($oid, '127.0.0.1', 'UnitTest/1.0', $now);
        TestAssert::assertSame(null, $sessions->validateAndTouch($created2['plain_token'], $now + 1801), 'Idle expiry must invalidate session');
        $created3 = $sessions->create($oid, '127.0.0.1', 'UnitTest/1.0', $now);
        TestAssert::assertSame(null, $sessions->validateAndTouch($created3['plain_token'], $now + 28801), 'Absolute expiry must invalidate session');

        // 8-role RBAC & time-bounded MOCK_EVALUATOR_READONLY
        $pearl = $repo->findOfficerByName('CARANDANG, PEARL');
        TestAssert::assertTrue($pearl !== null);
        $pearlId = (int) $pearl['officer_id'];
        $repo->replaceOfficerRoles($pearlId, ['MOCK_EVALUATOR_READONLY'], null, gmdate('Y-m-d H:i:s', $now + 600));
        $mockSess = $sessions->create($pearlId, '127.0.0.1', 'MockEval', $now);
        $validatedMock = $sessions->validateAndTouch($mockSess['plain_token'], $now + 10);
        TestAssert::assertTrue($validatedMock !== null);
        HttpGuard::requireRole($validatedMock, 'MOCK_EVALUATOR_READONLY', 'PIC');
        TestAssert::assertThrows(RuntimeException::class, static function () use ($validatedMock): void {
            HttpGuard::requireRole($validatedMock, 'MIS_ADMIN', 'CHAIRPERSON');
        });
        $expiredMock = $sessions->validateAndTouch($mockSess['plain_token'], $now + 601);
        TestAssert::assertTrue($expiredMock !== null);
        TestAssert::assertSame([], $expiredMock['roles'], 'Expired time-bounded role must drop automatically');
        TestAssert::assertTrue(is_array($seed));
        TestAssert::assertTrue($auth instanceof AuthService);
    },
];
