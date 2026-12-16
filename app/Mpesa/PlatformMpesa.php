<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Core\Config;
use App\Core\Router;

/**
 * The platform's own M-Pesa shortcode, where schools pay their subscription.
 * Its credentials live in .env (PLATFORM_MPESA_*), never in the database, and
 * are separate from every school's own Daraja keys.
 */
final class PlatformMpesa
{
    public function __construct(private readonly Config $config, private readonly Router $router)
    {
    }

    /** Credentials for STK pushes, or null while .env leaves them out. */
    public function credentials(): ?DarajaCredentials
    {
        $shortcode = trim($this->config->string('PLATFORM_MPESA_SHORTCODE'));
        $key = trim($this->config->string('PLATFORM_MPESA_CONSUMER_KEY'));
        $secret = trim($this->config->string('PLATFORM_MPESA_CONSUMER_SECRET'));
        if ($shortcode === '' || $key === '' || $secret === '' || $this->token() === null) {
            return null;
        }
        $till = trim($this->config->string('PLATFORM_MPESA_TILL_NUMBER'));
        return new DarajaCredentials(
            $this->config->string('PLATFORM_MPESA_ENVIRONMENT', 'sandbox') === 'production' ? 'production' : 'sandbox',
            $this->shortcodeType(),
            $shortcode,
            $till === '' ? null : $till,
            $key,
            $secret,
            trim($this->config->string('PLATFORM_MPESA_PASSKEY')) ?: null,
        );
    }

    public function shortcodeType(): string
    {
        return $this->config->string('PLATFORM_MPESA_SHORTCODE_TYPE', 'paybill') === 'till' ? 'till' : 'paybill';
    }

    /** What a school pays to by hand: the Paybill number (with the invoice as account) or the Till number. @return array{type: string, number: string}|null */
    public function payTo(): ?array
    {
        $number = $this->shortcodeType() === 'till'
            ? trim($this->config->string('PLATFORM_MPESA_TILL_NUMBER'))
            : trim($this->config->string('PLATFORM_MPESA_SHORTCODE'));
        return $number === '' ? null : ['type' => $this->shortcodeType(), 'number' => $number];
    }

    /** The secret path segment of the platform callback URLs; at least 32 characters or billing callbacks stay off. */
    public function token(): ?string
    {
        $token = trim($this->config->string('PLATFORM_MPESA_CALLBACK_TOKEN'));
        return strlen($token) >= 32 && preg_match('/^[A-Za-z0-9_-]+$/', $token) ? $token : null;
    }

    public function tokenMatches(string $token): bool
    {
        $expected = $this->token();
        return $expected !== null && hash_equals($expected, $token);
    }

    /** @return array{stk: string, confirm: string, validate: string}|null */
    public function callbackUrls(): ?array
    {
        $token = $this->token();
        if ($token === null) {
            return null;
        }
        $base = rtrim($this->config->string('MPESA_CALLBACK_BASE_URL') ?: $this->config->string('APP_URL'), '/');
        return [
            'stk' => $base . $this->router->url('hooks.platform.stk', ['token' => $token]),
            'confirm' => $base . $this->router->url('hooks.platform.c2b.confirm', ['token' => $token]),
            'validate' => $base . $this->router->url('hooks.platform.c2b.validate', ['token' => $token]),
        ];
    }
}
