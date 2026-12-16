<?php

declare(strict_types=1);

namespace App\Sms;

/**
 * One interface for every SMS provider. Swapping providers means one new
 * class and SMS_PROVIDER in .env. Senders never queue or log; SmsService does.
 */
interface SmsSender
{
    /** Short name stored in sms_log.provider. */
    public function name(): string;

    /** @param string $phone 2547XXXXXXXX */
    public function send(string $phone, string $message, ?string $senderId): SmsResult;
}
