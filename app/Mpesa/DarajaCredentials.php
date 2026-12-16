<?php

declare(strict_types=1);

namespace App\Mpesa;

/** Decrypted Daraja credentials of one school. Never logged or rendered. */
final class DarajaCredentials
{
    public function __construct(
        public readonly string $environment,
        public readonly string $shortcodeType,
        public readonly string $shortcode,
        public readonly ?string $tillNumber,
        public readonly string $consumerKey,
        public readonly string $consumerSecret,
        public readonly ?string $passkey,
    ) {
    }

    public function isTill(): bool
    {
        return $this->shortcodeType === 'till';
    }

    public function __debugInfo(): array
    {
        return ['environment' => $this->environment, 'shortcodeType' => $this->shortcodeType, 'shortcode' => $this->shortcode];
    }
}
