<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Encrypts secrets at rest (AI provider API keys) with AES-256-GCM.
 * Key: APP_KEY (base64, 32 bytes) if set, otherwise a key file created once in
 * STORAGE_PATH (outside the web root, mode 0600). Nobody needs to see or type it.
 */
final class Crypto
{
    private static ?string $key = null;

    private static function key(): string
    {
        if (self::$key !== null) {
            return self::$key;
        }
        $env = (string) Env::get('APP_KEY', '');
        if ($env !== '') {
            $raw = base64_decode(preg_replace('/^base64:/', '', $env), true);
            if ($raw !== false && strlen($raw) >= 32) {
                return self::$key = substr($raw, 0, 32);
            }
        }
        $file = STORAGE_PATH . '/app.key';
        if (!is_file($file)) {
            $fh = @fopen($file, 'x');
            if ($fh) {
                fwrite($fh, base64_encode(random_bytes(32)));
                fclose($fh);
                @chmod($file, 0600);
            }
        }
        $raw = base64_decode(trim((string) @file_get_contents($file)), true);
        if ($raw === false || strlen($raw) !== 32) {
            throw new \RuntimeException('Encryption key is missing or unreadable.');
        }
        return self::$key = $raw;
    }

    public static function encrypt(string $plain): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $ct = openssl_encrypt($plain, 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, $iv, $tag);
        if ($ct === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return 'v1:' . base64_encode($iv . $tag . $ct);
    }

    public static function decrypt(string $enc): string
    {
        if (!str_starts_with($enc, 'v1:')) {
            throw new \RuntimeException('Unknown secret format.');
        }
        $raw = base64_decode(substr($enc, 3), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new \RuntimeException('Secret is corrupted.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', self::key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
        if ($plain === false) {
            throw new \RuntimeException('Secret could not be decrypted (the app key changed?).');
        }
        return $plain;
    }
}
