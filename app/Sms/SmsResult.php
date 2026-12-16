<?php

declare(strict_types=1);

namespace App\Sms;

/** What the provider said about one message. Cost is a DECIMAL string in KES. */
final class SmsResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly ?string $providerId = null,
        public readonly string $cost = '0.0000',
        public readonly ?string $error = null,
        public readonly bool $retry = false,
    ) {
    }
}
