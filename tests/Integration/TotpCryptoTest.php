<?php
declare(strict_types=1);

use App\Config\Database;
use App\Config\Env;
use App\Config\Migrator;
use App\Security\CryptoService;
use App\Security\QrSvgRenderer;
use App\Security\TotpService;

return [
    'TotpCryptoTest::testAesGcmRfc6238ReplayGuardRecoveryAndSvgQr' => static function (): void {
        Env::load('test');
        $crypto = new CryptoService(Env::get('APP_ENCRYPTION_KEY'));

        // AES-256-GCM round-trip + tamper detection
        $enc = $crypto->encrypt('JBSWY3DPEHPK3PXP');
        TestAssert::assertSame('JBSWY3DPEHPK3PXP', $crypto->decrypt($enc['ciphertext'], $enc['iv_b64'], $enc['tag_b64']));
        TestAssert::assertThrows(RuntimeException::class, static function () use ($crypto, $enc): void {
            $crypto->decrypt($enc['ciphertext'], $enc['iv_b64'], base64_encode(str_repeat("\x00", 16)));
        });

        // RFC 6238 SHA-1 standard test vectors (secret = '12345678901234567890')
        $totp = new TotpService();
        $base32 = TotpService::base32Encode('12345678901234567890');
        TestAssert::assertSame('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', $base32);
        TestAssert::assertSame('287082', $totp->codeAt($base32, 59));
        TestAssert::assertSame('081804', $totp->codeAt($base32, 1111111109));
        TestAssert::assertSame('005924', $totp->codeAt($base32, 1234567890));

        // Atomic replay guard in DB
        require_once dirname(__DIR__, 2) . '/scripts/migrate.php';
        $pdo = Database::pdo('test');
        Migrator::migrate($pdo, dirname(__DIR__, 2) . '/sql/migrations');
        $pdo->exec("INSERT IGNORE INTO institutes (code, name) VALUES ('TOTP_T', 'TOTP Test')");
        $instId = (int) $pdo->query("SELECT institute_id FROM institutes WHERE code = 'TOTP_T'")->fetchColumn();
        $pdo->exec("DELETE FROM auth_recovery_codes WHERE officer_id IN (SELECT officer_id FROM officers WHERE full_name = 'TOTP, TESTER')");
        $pdo->exec("DELETE FROM auth_totp_secrets WHERE officer_id IN (SELECT officer_id FROM officers WHERE full_name = 'TOTP, TESTER')");
        $pdo->exec("DELETE FROM officers WHERE full_name = 'TOTP, TESTER'");
        $pdo->exec("INSERT INTO officers (full_name, institutional_title, institute_id, dual_hat_conflict_keys, is_active) VALUES ('TOTP, TESTER', 'Tester', $instId, '[]', 1)");
        $oid = (int) $pdo->lastInsertId();

        $secret = $totp->generateSecret();
        $totp->storeSecret($pdo, $crypto, $oid, $secret, true);
        $now = 1767080000;
        $code = $totp->codeAt($secret, $now);

        TestAssert::assertTrue($totp->verifyAndConsume($pdo, $crypto, $oid, $code, $now), 'First verification in slice succeeds');
        TestAssert::assertFalse($totp->verifyAndConsume($pdo, $crypto, $oid, $code, $now), 'Replay in same 30s slice must be rejected');
        TestAssert::assertTrue($totp->verifyAndConsume($pdo, $crypto, $oid, $totp->codeAt($secret, $now + 30), $now + 30), 'Next 30s slice succeeds');

        // 8 single-use recovery backup codes
        $codes = $totp->regenerateRecoveryCodes($pdo, $oid);
        TestAssert::assertSame(8, count($codes));
        TestAssert::assertTrue($totp->consumeRecoveryCode($pdo, $oid, $codes[0]), 'First use of recovery code succeeds');
        TestAssert::assertFalse($totp->consumeRecoveryCode($pdo, $oid, $codes[0]), 'Second use of same recovery code must fail');

        // Offline SVG QR rendering
        $uri = $totp->buildOtpAuthUri('tigno.joshua.acts@gmail.com', $secret);
        $svg = QrSvgRenderer::render($uri);
        TestAssert::assertContains('<svg', $svg);
        TestAssert::assertContains('viewBox=', $svg);
        TestAssert::assertFalse(str_contains($svg, '<img') || str_contains($svg, 'https://'), 'SVG QR must be 100% offline');

        // Cleanup
        $pdo->exec("DELETE FROM auth_recovery_codes WHERE officer_id = $oid");
        $pdo->exec("DELETE FROM auth_totp_secrets WHERE officer_id = $oid");
        $pdo->exec("DELETE FROM officers WHERE officer_id = $oid");
        $pdo->exec("DELETE FROM institutes WHERE institute_id = $instId");
    },
];
