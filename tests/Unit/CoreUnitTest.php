<?php
declare(strict_types=1);

use App\Domain\EvaluationService;
use App\Security\CryptoService;
use App\Security\HttpGuard;
use App\Security\Rbac;
use App\Security\TotpService;

return [
    'CoreUnitTest::testCryptoServiceAesGcmAadAndTamperDetection' => static function (): void {
        $crypto = new CryptoService(str_repeat('c', 64));
        $enc = $crypto->encrypt('MYSECRETBASE32KEY', '9');
        TestAssert::assertSame('MYSECRETBASE32KEY', $crypto->decrypt($enc['ciphertext'], $enc['iv_b64'], $enc['tag_b64'], '9'));
        TestAssert::assertThrows(RuntimeException::class, static function () use ($crypto, $enc): void {
            $crypto->decrypt($enc['ciphertext'], $enc['iv_b64'], $enc['tag_b64'], '10');
        });
        TestAssert::assertThrows(InvalidArgumentException::class, static function (): void {
            new CryptoService('abcd');
        });
    },
    'CoreUnitTest::testTotpBase32Rfc6238AndWindow' => static function (): void {
        $totp = new TotpService();
        $secret = $totp->generateSecret();
        TestAssert::assertTrue(strlen($secret) === 32, 'Generated Base32 secret must be 32 chars');
        $ts = 1700000000;
        $code = $totp->codeAt($secret, $ts);
        TestAssert::assertTrue((bool) preg_match('/^\d{6}$/', $code));
        TestAssert::assertTrue($totp->verifyCodeForSecret($secret, $code, $ts) !== null);
        TestAssert::assertTrue($totp->verifyCodeForSecret($secret, $code, $ts + 30) !== null, '±1 slice skew must pass');
        TestAssert::assertSame(null, $totp->verifyCodeForSecret($secret, $code, $ts + 120), 'Expired slice must fail');
    },
    'CoreUnitTest::testRbacMatrixAndSteeringRoles' => static function (): void {
        TestAssert::assertTrue(Rbac::isSuperAdmin(['SUPER_ADMIN']));
        TestAssert::assertTrue(Rbac::isSuperAdmin(['MIS_ADMIN']));
        TestAssert::assertFalse(Rbac::isSuperAdmin(['CHAIRPERSON']));
        TestAssert::assertTrue(Rbac::canManageCycles(['SECRETARIAT']));
        TestAssert::assertFalse(Rbac::canManageCycles(['CHAIRPERSON']));
        TestAssert::assertFalse(Rbac::canManageCycles(['PIC']));
        TestAssert::assertTrue(Rbac::isSteeringCommittee(['PROGRAM_CHAIR']));
        TestAssert::assertFalse(Rbac::isSteeringCommittee(['PIC']));
    },
    'CoreUnitTest::testHttpGuardCsrfAndSecurityHeaders' => static function (): void {
        $session = ['csrf_token' => str_repeat('a', 64)];
        HttpGuard::requireCsrf($session, str_repeat('a', 64));
        TestAssert::assertThrows(RuntimeException::class, static function () use ($session): void {
            HttpGuard::requireCsrf($session, 'wrong-csrf');
        });
        $headers = HttpGuard::securityHeaders(true);
        TestAssert::assertSame('DENY', $headers['X-Frame-Options'] ?? '');
        TestAssert::assertContains("default-src 'self'", $headers['Content-Security-Policy'] ?? '');
        TestAssert::assertTrue(isset($headers['Strict-Transport-Security']));
    },
    'CoreUnitTest::testEvaluationAreaLabels' => static function (): void {
        TestAssert::assertSame('APPLICATION', EvaluationService::officialAreaLabel('APPLICATION'));
        TestAssert::assertSame('LIBRARY (CMO NO. 22 S. 2021)', EvaluationService::officialAreaLabel('LIBRARY_CMO_22_S2021'));
    },
];
