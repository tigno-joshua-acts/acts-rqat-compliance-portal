<?php
declare(strict_types=1);

namespace App\Security;

use InvalidArgumentException;
use RuntimeException;

final class CryptoService
{
    private string $keyBytes;

    public function __construct(string $hexKey)
    {
        $raw = hex2bin(trim($hexKey));
        if ($raw === false || strlen($raw) !== 32) {
            throw new InvalidArgumentException('APP_ENCRYPTION_KEY must be a 64-character hex string.');
        }
        $this->keyBytes = $raw;
    }

    /**
     * @return array{ciphertext: string, iv_b64: string, tag_b64: string}
     */
    public function encrypt(string $plaintext, string $aad = ''): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $this->keyBytes, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false || $tag === '') {
            throw new RuntimeException('Encryption failed.');
        }
        return [
            'ciphertext' => base64_encode($cipher),
            'iv_b64' => base64_encode($iv),
            'tag_b64' => base64_encode($tag),
        ];
    }

    public function decrypt(string $ciphertextB64, string $ivB64, string $tagB64, string $aad = ''): string
    {
        $cipher = base64_decode($ciphertextB64, true);
        $iv = base64_decode($ivB64, true);
        $tag = base64_decode($tagB64, true);
        if ($cipher === false || $iv === false || $tag === false || strlen($iv) !== 12 || strlen($tag) !== 16) {
            throw new RuntimeException('Invalid encrypted payload.');
        }
        $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->keyBytes, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if ($plain === false && $aad !== '') {
            // Backward compatibility for rows encrypted prior to officer_id AAD binding
            $plain = openssl_decrypt($cipher, 'aes-256-gcm', $this->keyBytes, OPENSSL_RAW_DATA, $iv, $tag, '');
        }
        if ($plain === false) {
            throw new RuntimeException('Decryption or authentication tag verification failed.');
        }
        return $plain;
    }
}
