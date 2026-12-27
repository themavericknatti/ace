<?php

namespace Ace;

/**
 * Crypto — Lightweight authenticated encryption (AES-256-GCM), HMAC signing, and OTP/token helpers.
 */
class Crypto
{
    private const CIPHER = 'aes-256-gcm';
    private const IV_LENGTH = 12;
    private const TAG_LENGTH = 16;

    /**
     * Encrypt a plaintext string using AES-256-GCM. Returns a base64 payload (iv + tag + ciphertext).
     */
    public static function encrypt(string $plaintext, ?string $key = null): string
    {
        $binaryKey = self::deriveKey($key);
        $iv = random_bytes(self::IV_LENGTH);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, self::CIPHER, $binaryKey, OPENSSL_RAW_DATA, $iv, $tag, '', self::TAG_LENGTH);

        if ($ciphertext === false) {
            throw new \RuntimeException('Encryption failed.');
        }

        return base64_encode($iv . $tag . $ciphertext);
    }

    /**
     * Decrypt a payload created by Crypto::encrypt(). Returns null if tampered or key mismatches.
     */
    public static function decrypt(string $payload, ?string $key = null): ?string
    {
        $raw = base64_decode($payload, true);
        if ($raw === false || strlen($raw) < self::IV_LENGTH + self::TAG_LENGTH) {
            return null;
        }

        $iv = substr($raw, 0, self::IV_LENGTH);
        $tag = substr($raw, self::IV_LENGTH, self::TAG_LENGTH);
        $ciphertext = substr($raw, self::IV_LENGTH + self::TAG_LENGTH);

        $binaryKey = self::deriveKey($key);
        $plaintext = openssl_decrypt($ciphertext, self::CIPHER, $binaryKey, OPENSSL_RAW_DATA, $iv, $tag);

        return $plaintext === false ? null : $plaintext;
    }

    public static function hmacSign(string $data, ?string $secret = null, string $algo = 'sha256'): string
    {
        $key = self::resolveSecret($secret);
        return hash_hmac($algo, $data, $key);
    }

    public static function hmacVerify(string $data, string $signature, ?string $secret = null, string $algo = 'sha256'): bool
    {
        return hash_equals(self::hmacSign($data, $secret, $algo), $signature);
    }

    /**
     * Generate a cryptographically secure numeric OTP code (default 6 digits).
     */
    public static function otp(int $digits = 6): string
    {
        $digits = max(4, min(12, $digits));
        $max = (10 ** $digits) - 1;
        return str_pad((string) random_int(0, $max), $digits, '0', STR_PAD_LEFT);
    }

    /**
     * Generate a URL-safe random token.
     */
    public static function token(int $bytes = 32): string
    {
        return rtrim(strtr(base64_encode(random_bytes(max(1, $bytes))), '+/', '-_'), '=');
    }

    private static function deriveKey(?string $key): string
    {
        return hash('sha256', self::resolveSecret($key), true);
    }

    private static function resolveSecret(?string $secret): string
    {
        $resolved = $secret ?? ($_ENV['APP_KEY'] ?? '');
        if ($resolved === '') {
            throw new \RuntimeException('No encryption key provided and APP_KEY is not set.');
        }
        return $resolved;
    }
}
