<?php

declare(strict_types=1);

namespace App\Sms;

use Monolog\Logger;

/**
 * Local and test driver (SMS_PROVIDER=log): writes the message to the app log
 * instead of sending it. Costs nothing. Never use it in production.
 */
final class LogSmsSender implements SmsSender
{
    public function __construct(private readonly Logger $logger)
    {
    }

    public function name(): string
    {
        return 'log';
    }

    public function send(string $phone, string $message, ?string $senderId): SmsResult
    {
        $this->logger->info('SMS (log driver, not sent)', ['to_last_digits' => substr($phone, -3), 'sender' => $senderId, 'length' => mb_strlen($message)]);
        return new SmsResult(true, 'log-' . bin2hex(random_bytes(6)));
    }
}
