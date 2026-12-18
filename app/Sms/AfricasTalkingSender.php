<?php

declare(strict_types=1);

namespace App\Sms;

use App\Core\Config;
use App\Support\HttpClient;

/**
 * Africa's Talking bulk SMS (SMS_PROVIDER=africastalking). AT_ENVIRONMENT=sandbox
 * sends to the AT simulator only; production sends real messages and costs money.
 */
final class AfricasTalkingSender implements SmsSender
{
    private const URLS = [
        'sandbox' => 'https://api.sandbox.africastalking.com/version1/messaging',
        'production' => 'https://api.africastalking.com/version1/messaging',
    ];

    /** AT recipient status codes that mean the message was accepted. */
    private const ACCEPTED = [100, 101, 102];

    /** Plain-English reasons for the recipient statuses AT refuses with. */
    private const REFUSED = [
        'UserInBlacklist' => 'That number has opted out of SMS from this account. Remove it from the blacklist in the AT dashboard (SMS, Opt outs) or send to another number',
        'InvalidSenderId' => 'SMS_SENDER_ID is not registered on this AT account: register it in the dashboard or leave SMS_SENDER_ID empty',
        'InvalidPhoneNumber' => 'That is not a real mobile number',
        'InsufficientBalance' => 'The Africa\'s Talking wallet is empty: top it up, then resend',
        'UserInSuspendedAccount' => 'The Africa\'s Talking account is suspended',
        'NotOptedOut' => 'That number has not opted in to messages from this sender',
    ];

    public function __construct(private readonly HttpClient $http, private readonly Config $config)
    {
    }

    public function name(): string
    {
        return 'africastalking';
    }

    public function send(string $phone, string $message, ?string $senderId): SmsResult
    {
        $username = trim($this->config->string('AT_USERNAME'));
        $apiKey = trim($this->config->string('AT_API_KEY'));
        if ($username === '' || $apiKey === '') {
            return new SmsResult(false, null, '0.0000', 'AT_USERNAME and AT_API_KEY are not set.', true);
        }
        $environment = $this->config->string('AT_ENVIRONMENT', 'sandbox') === 'production' ? 'production' : 'sandbox';
        $params = ['username' => $username, 'to' => '+' . $phone, 'message' => $message];
        if ($senderId !== null && $senderId !== '' && $environment === 'production') {
            $params['from'] = $senderId;
        }
        $response = $this->http->request('POST', self::URLS[$environment], [
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'apiKey' => $apiKey,
        ], http_build_query($params), 20);

        if ($response->error !== null) {
            return new SmsResult(false, null, '0.0000', 'Network: ' . $response->error, true);
        }
        $recipient = $response->json()['SMSMessageData']['Recipients'][0] ?? null;
        if (!is_array($recipient)) {
            $text = (string) ($response->json()['SMSMessageData']['Message'] ?? '');
            if ($text === '') {
                $text = trim(strip_tags($response->body));
            }
            $hint = match ($response->status) {
                401 => ' Check AT_USERNAME and AT_API_KEY, and AT_ENVIRONMENT: a sandbox key only works with AT_ENVIRONMENT=sandbox.',
                403 => ' The Africa\'s Talking account may need the SMS product enabled for this app.',
                default => '',
            };
            return new SmsResult(false, null, '0.0000', 'HTTP ' . $response->status . ': ' . mb_substr($text, 0, 120) . $hint, $response->status >= 500 || $response->status === 429);
        }
        $cost = self::cost((string) ($recipient['cost'] ?? '0'));
        if (in_array((int) ($recipient['statusCode'] ?? 0), self::ACCEPTED, true)) {
            return new SmsResult(true, (string) ($recipient['messageId'] ?? ''), $cost);
        }
        $status = (string) ($recipient['status'] ?? 'Rejected');
        $why = self::REFUSED[$status] ?? null;
        $error = mb_substr($status . ($why === null ? '' : ': ' . $why), 0, 250);
        return new SmsResult(false, ($recipient['messageId'] ?? 'None') === 'None' ? null : (string) $recipient['messageId'], $cost, $error);
    }

    /** "KES 0.8000" to "0.8000". */
    public static function cost(string $text): string
    {
        if (preg_match('/(\d+(?:\.\d+)?)/', $text, $m) !== 1) {
            return '0.0000';
        }
        return number_format((float) $m[1], 4, '.', '');
    }
}
