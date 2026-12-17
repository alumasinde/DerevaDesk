<?php

declare(strict_types=1);

namespace App\Core;

use Dotenv\Dotenv;

/**
 * Reads .env once and exposes typed values. Templates get the identity values
 * as the Twig global `app`; nothing else reads $_ENV directly.
 */
final class Config
{
    /** @param array<string, string> $values */
    public function __construct(private array $values)
    {
    }

    public static function load(string $basePath): self
    {
        if (is_file($basePath . '/.env')) {
            Dotenv::createImmutable($basePath)->safeLoad();
        }
        $values = [];
        foreach (array_merge($_ENV, getenv()) as $key => $value) {
            if (is_string($value)) {
                $values[$key] = $value;
            }
        }
        return new self($values);
    }

    /** The app's install root; storage and public dirs hang off it. */
    public function basePath(): string
    {
        return dirname(__DIR__, 2);
    }

    /** @param array<string, string> $overrides */
    public function with(array $overrides): self
    {
        return new self(array_merge($this->values, $overrides));
    }

    public function get(string $key, ?string $default = null): ?string
    {
        $value = $this->values[$key] ?? null;
        return ($value === null || $value === '') ? $default : $value;
    }

    public function string(string $key, string $default = ''): string
    {
        return $this->get($key, $default) ?? $default;
    }

    public function int(string $key, int $default): int
    {
        $value = $this->get($key);
        return $value !== null && is_numeric($value) ? (int) $value : $default;
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key);
        if ($value === null) {
            return $default;
        }
        return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
    }

    public function isProduction(): bool
    {
        return $this->string('APP_ENV', 'production') === 'production';
    }

    public function debug(): bool
    {
        return $this->bool('APP_DEBUG') && !$this->isProduction();
    }

    /**
     * Configurable names and contacts, shared with every template as `app`.
     *
     * @return array<string, string>
     */
    public function identity(): array
    {
        $name = $this->string('APP_NAME', 'DerevaDesk');
        return [
            'name' => $name,
            'tagline' => $this->string('APP_TAGLINE'),
            'company_name' => $this->string('APP_COMPANY_NAME'),
            'url' => rtrim($this->string('APP_URL'), '/'),
            'status_url' => $this->string('APP_STATUS_URL'),
            'env' => $this->string('APP_ENV', 'production'),
            'support_email' => $this->string('SUPPORT_EMAIL'),
            'support_phone' => $this->string('SUPPORT_PHONE'),
            'support_whatsapp' => $this->string('SUPPORT_WHATSAPP'),
            'support_hours' => $this->string('SUPPORT_HOURS'),
            'signup' => $this->bool('SIGNUP_ENABLED', true),
            'sms_sender_id' => $this->string('SMS_SENDER_ID'),
            'sms_signature' => $this->string('SMS_SIGNATURE', $name),
            'logo_path' => $this->string('BRAND_LOGO_PATH', '/assets/brand/logo.svg'),
            'icon_path' => $this->string('BRAND_ICON_PATH', '/assets/brand/icon.svg'),
            'theme_color' => $this->string('BRAND_THEME_COLOR', '#1F52CC'),
            'timezone' => $this->string('APP_TIMEZONE', 'Africa/Nairobi'),
            'locale' => $this->string('APP_LOCALE', 'en'),
            'currency' => $this->string('APP_CURRENCY', 'KES'),
        ];
    }
}
