<?php

declare(strict_types=1);

namespace App\Core;

/**
 * Session data with flash messages. In the web it wraps $_SESSION; tests pass
 * an array so HTTP flows can run without PHP's session handler.
 */
final class Session
{
    /** @var array<string, mixed> */
    private array $data;

    private bool $native;

    /** @param array<string, mixed>|null $data null to use the native session */
    public function __construct(?array &$data = null)
    {
        $this->native = $data === null;
        if ($this->native) {
            $this->data = &$_SESSION;
        } else {
            $this->data = &$data;
        }
    }

    public static function startNative(Config $config): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            return;
        }
        $secure = str_starts_with($config->string('APP_URL'), 'https://');
        session_name($config->string('SESSION_NAME', 'derevadesk_session'));
        session_set_cookie_params([
            'lifetime' => 0,
            'path' => '/',
            'secure' => $secure,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        ini_set('session.gc_maxlifetime', (string) ($config->int('SESSION_LIFETIME_MINUTES', 480) * 60));
        session_start();
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->data[$key] ?? $default;
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
    }

    public function forget(string $key): void
    {
        unset($this->data[$key]);
    }

    public function flash(string $message, string $type = 'success'): void
    {
        $this->data['_flash'][] = ['message' => $message, 'type' => $type];
    }

    /** @return list<array{message: string, type: string}> */
    public function takeFlashes(): array
    {
        $flashes = $this->data['_flash'] ?? [];
        unset($this->data['_flash']);
        return $flashes;
    }

    /** New session id at login so a fixed id can't be reused; keeps the data. */
    /** A new session id for the same signed-in user; the CSRF token stays so open pages keep working. */
    public function regenerateId(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
    }

    public function regenerate(): void
    {
        if ($this->native && session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        unset($this->data['_csrf']);
    }

    public function clear(): void
    {
        foreach (array_keys($this->data) as $key) {
            unset($this->data[$key]);
        }
        $this->regenerate();
    }
}
