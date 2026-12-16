<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Sms\SmsResult;
use App\Sms\SmsSender;

/** Keeps messages in memory instead of sending them. */
final class FakeSmsSender implements SmsSender
{
    /** @var list<array{phone: string, message: string, sender: ?string}> */
    public array $sent = [];

    public ?SmsResult $next = null;

    public function name(): string
    {
        return 'fake';
    }

    public function send(string $phone, string $message, ?string $senderId): SmsResult
    {
        $this->sent[] = ['phone' => $phone, 'message' => $message, 'sender' => $senderId];
        return $this->next ?? new SmsResult(true, 'fake-' . count($this->sent), '0.8000');
    }
}
