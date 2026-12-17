<?php

declare(strict_types=1);

namespace App\Core;

use RuntimeException;

/**
 * Encrypts secrets stored in the database (Daraja keys, passkeys, callback
 * tokens) with a key derived from APP_KEY. Two formats:
 *   v1:<base64>   libsodium secretbox (nonce + ciphertext), used when the
 *                 sodium extension is loaded. All existing rows are this.
 *   v2:<base64>   AES-256-GCM through OpenSSL (iv + tag + ciphertext), for
 *                 hosts compiled without sodium (some shared hosting).
 * A v1 value cannot be opened without sodium; a v2 value opens anywhere.
 * Changing APP_KEY makes stored secrets unreadable, so owners would have to
 * enter them again.
 */
final class Encrypter
{
    private const PREFIX = 'v1:';
    private const PREFIX_OPENSSL = 'v2:';
    private const IV_BYTES = 12;   // standard GCM nonce
    private const TAG_BYTES = 16;

    private string $key;
    private bool $sodium;

    public function __construct(string $appKey)
    {
        $raw = str_starts_with($appKey, 'base64:') ? (string) base64_decode(substr($appKey, 7), true) : $appKey;
        if (strlen($raw) < 32) {
            throw new RuntimeException('APP_KEY is missing or shorter than 32 bytes. Generate one with: php -r \'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;\'');
        }
        $this->sodium = function_exists('sodium_crypto_secretbox');
        $this->key = $this->sodium
            ? sodium_crypto_generichash($raw, 'derevadesk-secrets', SODIUM_CRYPTO_SECRETBOX_KEYBYTES)
            : hash('sha256', 'derevadesk-secrets' . $raw, true);
    }

    public static function fromConfig(Config $config): self
    {
        return new self($config->string('APP_KEY'));
    }

    public function encrypt(string $plain): string
    {
        if (!$this->sodium) {
            $iv = random_bytes(self::IV_BYTES);
            $cipher = openssl_encrypt($plain, 'aes-256-gcm', $this->key, OPENSSL_RAW_DATA, $iv, $tag);
            if ($cipher === false) {
                throw new RuntimeException('Encryption failed.');
            }
            return self::PREFIX_OPENSSL . base64_encode($iv . $tag . $cipher);
        }
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        return self::PREFIX . base64_encode($nonce . sodium_crypto_secretbox($plain, $nonce, $this->key));
    }

    public function decrypt(string $stored): string
    {
        if (str_starts_with($stored, self::PREFIX_OPENSSL)) {
            return $this->decryptOpenssl(substr($stored, strlen(self::PREFIX_OPENSSL)));
        }
        if (!str_starts_with($stored, self::PREFIX)) {
            throw new RuntimeException('Not an encrypted value.');
        }
        if (!$this->sodium) {
            throw new RuntimeException('This value was encrypted with libsodium; enable the sodium extension to read it.');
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

    private function decryptOpenssl(string $payload): string
    {
        $bytes = base64_decode($payload, true);
        if ($bytes === false || strlen($bytes) <= self::IV_BYTES + self::TAG_BYTES) {
            throw new RuntimeException('Encrypted value is damaged.');
        }
        $plain = openssl_decrypt(
            substr($bytes, self::IV_BYTES + self::TAG_BYTES),
            'aes-256-gcm',
            $this->key,
            OPENSSL_RAW_DATA,
            substr($bytes, 0, self::IV_BYTES),
            substr($bytes, self::IV_BYTES, self::TAG_BYTES),
        );
        if ($plain === false) {
            throw new RuntimeException('Encrypted value could not be read. Was APP_KEY changed?');
        }
        return $plain;
    }
}
