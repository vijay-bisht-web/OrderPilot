<?php

/**
 * Encrypts secrets (API tokens) before they are stored in the database.
 * Uses AES-256-GCM with the APP_KEY from .env. Without that key the data cannot be read,
 * so back the key up together with your database backups.
 */
class Crypto
{
    private static function key(): string
    {
        $raw = env('APP_KEY');

        if (!$raw || !str_starts_with($raw, 'base64:')) {
            throw new RuntimeException('APP_KEY is missing in .env. Run: php database/generate_key.php');
        }

        $key = base64_decode(substr($raw, 7), true);

        if ($key === false || strlen($key) !== 32) {
            throw new RuntimeException('APP_KEY in .env is not valid. Run: php database/generate_key.php');
        }

        return $key;
    }

    public static function encrypt(string $plain): string
    {
        $iv     = random_bytes(12);
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);

        if ($cipher === false) {
            throw new RuntimeException('Encryption failed.');
        }

        return 'v1:' . base64_encode($iv . $tag . $cipher);
    }

    public static function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, 'v1:')) {
            throw new RuntimeException('Unknown encrypted format.');
        }

        $raw = base64_decode(substr($stored, 3), true);

        if ($raw === false || strlen($raw) < 29) {
            throw new RuntimeException('Encrypted data is damaged.');
        }

        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));

        if ($plain === false) {
            throw new RuntimeException('Could not decrypt. The APP_KEY may have changed.');
        }

        return $plain;
    }
}
