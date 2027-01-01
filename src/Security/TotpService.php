<?php
declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;
use PDO;

final class TotpService
{
    private const BASE32_ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public function generateSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function base32Encode(string $binary): string
    {
        $bits = '';
        $len = strlen($binary);
        for ($i = 0; $i < $len; $i++) {
            $bits .= str_pad(decbin(ord($binary[$i])), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $chunk = str_pad($chunk, 5, '0', STR_PAD_RIGHT);
            $out .= self::BASE32_ALPHABET[bindec($chunk)];
        }
        return $out;
    }

    public static function base32Decode(string $base32): string
    {
        $clean = strtoupper(preg_replace('/[^A-Z2-7]/', '', $base32) ?? '');
        if ($clean === '') {
            throw new InvalidArgumentException('Invalid Base32 secret.');
        }
        $bits = '';
        $len = strlen($clean);
        for ($i = 0; $i < $len; $i++) {
            $idx = strpos(self::BASE32_ALPHABET, $clean[$i]);
            if ($idx === false) {
                throw new InvalidArgumentException('Invalid Base32 character.');
            }
            $bits .= str_pad(decbin($idx), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byteBits) {
            if (strlen($byteBits) === 8) {
                $out .= chr((int) bindec($byteBits));
            }
        }
        return $out;
    }

    public function codeAt(string $base32Secret, int $unixTimestamp, int $period = 30, int $digits = 6): string
    {
        $secretBin = self::base32Decode($base32Secret);
        $counter = intdiv($unixTimestamp, $period);
        $counterBin = pack('N2', ($counter >> 32) & 0xFFFFFFFF, $counter & 0xFFFFFFFF);
        $hmac = hash_hmac('sha1', $counterBin, $secretBin, true);
        $offset = ord($hmac[19]) & 0x0F;
        $binaryCode = ((ord($hmac[$offset]) & 0x7F) << 24)
            | ((ord($hmac[$offset + 1]) & 0xFF) << 16)
            | ((ord($hmac[$offset + 2]) & 0xFF) << 8)
            | (ord($hmac[$offset + 3]) & 0xFF);
        $otp = $binaryCode % (10 ** $digits);
        return str_pad((string) $otp, $digits, '0', STR_PAD_LEFT);
    }

    public function buildOtpAuthUri(string $loginId, string $base32Secret, string $issuer = 'ACTSRQAT'): string
    {
        $cleanLogin = preg_replace('/[^A-Za-z0-9._@-]/', '', $loginId) ?? 'officer';
        $label = strlen($cleanLogin) > 18 ? substr($cleanLogin, 0, 18) : $cleanLogin;
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $label)
            . '?secret=' . rawurlencode($base32Secret)
            . '&issuer=' . rawurlencode($issuer);
    }

    public function storeSecret(PDO $pdo, CryptoService $crypto, int $officerId, string $base32Secret, bool $verified = false): void
    {
        $enc = $crypto->encrypt($base32Secret, (string) $officerId);
        $stmt = $pdo->prepare(
            'INSERT INTO auth_totp_secrets (officer_id, encrypted_secret, iv_b64, tag_b64, last_used_time_slice, is_verified)
             VALUES (?, ?, ?, ?, 0, ?)
             ON DUPLICATE KEY UPDATE encrypted_secret = VALUES(encrypted_secret), iv_b64 = VALUES(iv_b64), tag_b64 = VALUES(tag_b64), last_used_time_slice = 0, is_verified = VALUES(is_verified)'
        );
        $stmt->execute([$officerId, $enc['ciphertext'], $enc['iv_b64'], $enc['tag_b64'], $verified ? 1 : 0]);
    }

    public function verifyCodeForSecret(string $base32Secret, string $code, int $unixTimestamp): ?int
    {
        $cleanCode = trim($code);
        if (!preg_match('/^\d{6}$/', $cleanCode)) {
            return null;
        }
        $currentSlice = intdiv($unixTimestamp, 30);
        for ($delta = -1; $delta <= 1; $delta++) {
            $slice = $currentSlice + $delta;
            if ($slice < 0) {
                continue;
            }
            $expected = $this->codeAt($base32Secret, $slice * 30);
            if (hash_equals($expected, $cleanCode)) {
                return $slice;
            }
        }
        return null;
    }

    public function verifyAndConsume(PDO $pdo, CryptoService $crypto, int $officerId, string $code, ?int $unixTimestamp = null): bool
    {
        $ts = $unixTimestamp ?? time();
        $stmt = $pdo->prepare('SELECT encrypted_secret, iv_b64, tag_b64, last_used_time_slice, is_verified FROM auth_totp_secrets WHERE officer_id = ?');
        $stmt->execute([$officerId]);
        $row = $stmt->fetch();
        if (!is_array($row) || (int) $row['is_verified'] !== 1) {
            return false;
        }
        $secret = $crypto->decrypt((string) $row['encrypted_secret'], (string) $row['iv_b64'], (string) $row['tag_b64'], (string) $officerId);
        $matchedSlice = $this->verifyCodeForSecret($secret, $code, $ts);
        if ($matchedSlice === null) {
            return false;
        }

        // Atomic replay guard: only succeeds if matchedSlice > last_used_time_slice
        $upd = $pdo->prepare(
            'UPDATE auth_totp_secrets SET last_used_time_slice = ? WHERE officer_id = ? AND last_used_time_slice < ?'
        );
        $upd->execute([$matchedSlice, $officerId, $matchedSlice]);
        return $upd->rowCount() === 1;
    }

    /**
     * @return list<string>
     */
    public function regenerateRecoveryCodes(PDO $pdo, int $officerId, int $count = 8): array
    {
        $pdo->prepare('DELETE FROM auth_recovery_codes WHERE officer_id = ?')->execute([$officerId]);
        $ins = $pdo->prepare('INSERT INTO auth_recovery_codes (officer_id, code_hash) VALUES (?, ?)');
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $plainCodes = [];
        for ($i = 0; $i < $count; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= $alphabet[random_int(0, strlen($alphabet) - 1)];
            }
            $formatted = substr($raw, 0, 4) . '-' . substr($raw, 4, 4) . '-' . substr($raw, 8, 2);
            $plainCodes[] = $formatted;
            $ins->execute([$officerId, password_hash(str_replace('-', '', $formatted), PASSWORD_ARGON2ID)]);
        }
        return $plainCodes;
    }

    public function consumeRecoveryCode(PDO $pdo, int $officerId, string $candidate): bool
    {
        $normalized = strtoupper(str_replace(['-', ' '], '', trim($candidate)));
        if ($normalized === '') {
            return false;
        }
        $stmt = $pdo->prepare('SELECT recovery_id, code_hash FROM auth_recovery_codes WHERE officer_id = ? AND used_at IS NULL');
        $stmt->execute([$officerId]);
        foreach ($stmt->fetchAll() as $row) {
            if (password_verify($normalized, (string) $row['code_hash'])) {
                $upd = $pdo->prepare('UPDATE auth_recovery_codes SET used_at = UTC_TIMESTAMP() WHERE recovery_id = ? AND used_at IS NULL');
                $upd->execute([(int) $row['recovery_id']]);
                return $upd->rowCount() === 1;
            }
        }
        return false;
    }
}
