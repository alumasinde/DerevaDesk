<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Encrypts secrets stored in the database (Daraja keys, passkeys, callback
 * tokens) with libsodium's secretbox and a key derived from APP_KEY.
 * Values look like "v1:<base64 nonce+ciphertext>". Changing APP_KEY makes
 * stored secrets unreadable, so owners would have to enter them again.
 */
final class Encrypter
{
    private const PREFIX = 'v1:';

    private string $key;

    public function __construct(string $appKey)
    {
        $raw = str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
        if (strlen($raw) < 32) {
            throw new RuntimeException('APP_KEY is missing or shorter than 32 bytes. Generate one with: php -r \'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;\'');
        }
        $this->key = sodium_crypto_generichash($raw, 'derevadesk-secrets', SODIUM_CRYPTO_SECRETBOX_KEYBYTES);
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->string('APP_KEY'));
    }

    public function encrypt(string $plain): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $stored): string
    {
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new RuntimeException('Not an encrypted value.');
        }
        $bytes = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($bytes === false || strlen($bytes) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            throw new RuntimeException('Encrypted value is damaged.');
        }
        $plain = sodium_crypto_secretbox_open(
            substr($bytes, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($bytes, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key,
        );
        if ($plain === false) {
            throw new RuntimeException('Encrypted value could not be read. Was APP_KEY changed?');
        }
        return $plain;
    }

    /** One-way hash for looking a secret up without storing it in plain text. */
    public function hash(string $plain): string
    {
        return hash_hmac('sha256', $plain, $this->key);
    }
}
