<?php
namespace App\Services;

class EncryptionService
{
    private const CIPHER = 'aes-256-gcm';

    /** Derive the AES key from APP_KEY; a missing, short or placeholder key is refused rather than silently used. */
    private static function key(): string
    {
        $k = (string)env('APP_KEY', '');
        if (strlen($k) < 32 || str_starts_with($k, 'change-me')) throw new \RuntimeException('APP_KEY is missing or too weak (need 32+ random characters). Generate one with: php database/generate_key.php');
        return hash('sha256', $k, true);
    }

    public static function encrypt(string $plain): string
    {
        $key = self::key();
        $iv  = random_bytes(12);
        $enc = openssl_encrypt($plain, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv, $tag);
        return base64_encode($iv . $tag . $enc);
    }

    public static function decrypt(string $data): ?string
    {
        $key = self::key();
        $raw = base64_decode($data);
        $out = openssl_decrypt(substr($raw, 28), self::CIPHER, $key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        return $out === false ? null : $out;
    }
}
