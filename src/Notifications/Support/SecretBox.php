<?php

declare(strict_types=1);

namespace App\Notifications\Support;

/**
 * Encrypts organization secrets (webhook signing secret, Whatomate API key) before they are
 * stored in MySQL, so database dumps and backups do not contain them in plain text.
 * AES-256-GCM via OpenSSL (already required by the app). The key is NOTIFY_ENCRYPTION_KEY in .env.
 *
 * The "context" (e.g. "org:3:api_key") is bound as associated data, so a ciphertext copied
 * into another row or column fails to decrypt.
 */
final class SecretBox
{
    private const PREFIX = 'v1:';

    public function __construct(private readonly string $key)
    {
        if (strlen($key) !== 32) {
            throw new \InvalidArgumentException('Encryption key must be 32 bytes.');
        }
    }

    public static function generateKey(): string
    {
        return base64_encode(random_bytes(32));
    }

    public function encrypt(string $plaintext, string $context): string
    {
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($plaintext, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag, $context, 16);
        if ($cipher === false) {
            throw new \RuntimeException('Encryption failed.');
        }
        return self::PREFIX . base64_encode($iv . $tag . $cipher);
    }

    /** @throws \RuntimeException when the value was encrypted with another key or tampered with */
    public function decrypt(string $stored, string $context): string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new \RuntimeException('Unknown secret format.');
        }
        $raw = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($raw === false || strlen($raw) < 29) {
            throw new \RuntimeException('Corrupt secret.');
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), $context);
        if ($plain === false) {
            throw new \RuntimeException('Secret could not be decrypted. Was NOTIFY_ENCRYPTION_KEY changed?');
        }
        return $plain;
    }
}
