<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Domain\RosterRepository;
use App\Domain\Seeder;
use App\Security\AuthService;
use App\Security\CryptoService;
use App\Security\RateLimiter;
use App\Security\TotpService;

return [
    'AuthLifecycleTest::testActivationLoginRateLimitZeroEmailRecoveryAndDeactivation' => static function (): void {
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        require_once dirname(__DIR__, 2) . '/scripts/seed.php';

        Env::load('test');
        Database::ensureDatabase('test');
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
        $limiter = new RateLimiter($pdo);
        $auth = new AuthService($pdo, $crypto, $totp, $limiter);

        $token = (string) $seed['bootstrap_token'];
        $enroll = $auth->beginActivationEnrollment($token);
        TestAssert::assertContains('<svg', $enroll['svg_qr']);

        $now = 1767090000;
        $code1 = $totp->codeAt($enroll['base32_secret'], $now);
        $activated = $auth->completeActivation($token, 'StrongPass!2026#Acts', $code1, '127.0.0.1', $now);
        TestAssert::assertSame(8, count($activated['recovery_codes']));

        // Reusing consumed activation token fails
        TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $token, $code1, $now): void {
            $auth->completeActivation($token, 'StrongPass!2026#Acts', $code1, '127.0.0.1', $now + 30);
        });

        // Login succeeds in next 30s window
        $login = $auth->login('tigno.joshua.acts@gmail.com', 'StrongPass!2026#Acts', $totp->codeAt($enroll['base32_secret'], $now + 30), '127.0.0.1', $now + 30);
        TestAssert::assertSame('TIGNO, JOSHUA', $login['full_name']);

        // Generic error on unknown user vs wrong password, and 5 failures -> 429 on 6th
        $err1 = TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $now): void {
            $auth->login('nonexistent@gmail.com', 'WrongPass1234', '000000', '10.0.0.5', $now + 60);
        });
        $err2 = TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $now): void {
            $auth->login('tigno.joshua.acts@gmail.com', 'WrongPass1234', '000000', '10.0.0.6', $now + 60);
        });
        TestAssert::assertSame($err1->getMessage(), $err2->getMessage(), 'Login errors must be generic');

        for ($i = 0; $i < 4; $i++) {
            TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $now): void {
                $auth->login('tigno.joshua.acts@gmail.com', 'WrongPass1234', '000000', '10.0.0.7', $now + 60);
            });
        }
        $rateErr = TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $now): void {
            $auth->login('tigno.joshua.acts@gmail.com', 'StrongPass!2026#Acts', '123456', '10.0.0.7', $now + 60);
        });
        TestAssert::assertSame(429, $rateErr->getCode());

        // Zero-email self-service password reset using TOTP + 1 recovery code
        $limiter->clear('login:tigno.joshua.acts@gmail.com');
        $limiter->clear('ip:10.0.0.7');
        $auth->resetPasswordSelfService(
            'tigno.joshua.acts@gmail.com',
            $totp->codeAt($enroll['base32_secret'], $now + 90),
            $activated['recovery_codes'][0],
            'NewStrongPass!2027',
            '127.0.0.1',
            $now + 90
        );
        $login2 = $auth->login('tigno.joshua.acts@gmail.com', 'NewStrongPass!2027', $totp->codeAt($enroll['base32_secret'], $now + 120), '127.0.0.1', $now + 120);
        TestAssert::assertSame('TIGNO, JOSHUA', $login2['full_name']);

        // Deactivation blocks login while preserving officer record
        $repo = new RosterRepository($pdo);
        $pearl = $repo->findOfficerByName('CARANDANG, PEARL');
        TestAssert::assertTrue($pearl !== null);
        $pTok = $auth->issueToken((int) $pearl['officer_id'], 'pearl.personal@gmail.com', 'ACTIVATE', $login2['officer_id'], 3600, '127.0.0.1');
        $pEnroll = $auth->beginActivationEnrollment($pTok);
        TestAssert::assertFalse($pEnroll['totp_required'], 'PIC activation should not require TOTP by default');
        $auth->completeActivation($pTok, 'PearlSecret!2026', '', '127.0.0.1', $now + 150);

        $auth->deactivateOfficer((int) $pearl['officer_id'], $login2['officer_id'], '127.0.0.1');
        TestAssert::assertThrows(RuntimeException::class, static function () use ($auth, $now): void {
            $auth->loginPasswordOnly('pearl.personal@gmail.com', 'PearlSecret!2026', '127.0.0.1', $now + 180);
        });
        TestAssert::assertTrue($repo->findOfficerById((int) $pearl['officer_id']) !== null, 'Deactivated officer record must remain for audit history');

        // Re-enrollment via /setup-totp path (beginOfficerTotpEnrollment + completeOfficerTotpEnrollment)
        $pdo->prepare('DELETE FROM auth_totp_secrets WHERE officer_id = ?')->execute([$login2['officer_id']]);
        $reEnroll = $auth->beginOfficerTotpEnrollment($login2['officer_id']);
        TestAssert::assertTrue(strlen($reEnroll['base32_secret']) >= 16, 'Re-enrollment must generate Base32 secret');
        TestAssert::assertTrue(str_contains($reEnroll['otpauth_uri'], 'secret=' . $reEnroll['base32_secret']), 'otpauth URI must embed generated secret');
        TestAssert::assertTrue(str_contains($reEnroll['svg_qr'], '<svg'), 'Re-enrollment must render SVG QR');
        $recovery = $auth->completeOfficerTotpEnrollment(
            $login2['officer_id'],
            $totp->codeAt($reEnroll['base32_secret'], time()),
            '127.0.0.1'
        );
        TestAssert::assertSame(8, count($recovery), 'Completing TOTP enrollment must issue 8 recovery codes');
    },
];
