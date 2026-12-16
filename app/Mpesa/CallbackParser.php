<?php

declare(strict_types=1);

namespace App\Mpesa;

use DateTimeImmutable;
use DateTimeZone;

/**
 * Pulls the fields we search and match on out of Daraja callback payloads.
 * Returns null when the shape is not one Daraja sends.
 */
final class CallbackParser
{
    /** @param array<string, mixed> $payload @return array<string, mixed>|null */
    public static function stk(array $payload): ?array
    {
        $cb = $payload['Body']['stkCallback'] ?? null;
        if (!is_array($cb) || !is_string($cb['CheckoutRequestID'] ?? null) || !array_key_exists('ResultCode', $cb)) {
            return null;
        }
        $items = [];
        foreach ((array) ($cb['CallbackMetadata']['Item'] ?? []) as $item) {
            if (is_array($item) && isset($item['Name'])) {
                $items[(string) $item['Name']] = $item['Value'] ?? null;
            }
        }
        return [
            'checkout_request_id' => mb_substr($cb['CheckoutRequestID'], 0, 64),
            'result_code' => (string) $cb['ResultCode'],
            'result_desc' => mb_substr((string) ($cb['ResultDesc'] ?? ''), 0, 255),
            'receipt' => self::receipt($items['MpesaReceiptNumber'] ?? null),
            'amount' => self::amount($items['Amount'] ?? null),
            'phone' => isset($items['PhoneNumber']) ? mb_substr((string) $items['PhoneNumber'], 0, 100) : null,
            'transaction_at' => self::time($items['TransactionDate'] ?? null),
        ];
    }

    /** Paybill/Till confirmation or validation. @param array<string, mixed> $payload @return array<string, mixed>|null */
    public static function c2b(array $payload): ?array
    {
        if (!is_scalar($payload['TransID'] ?? null) || !is_scalar($payload['TransAmount'] ?? null)) {
            return null;
        }
        $name = trim(implode(' ', array_filter(array_map(
            static fn ($v): string => is_scalar($v) ? trim((string) $v) : '',
            [$payload['FirstName'] ?? '', $payload['MiddleName'] ?? '', $payload['LastName'] ?? ''],
        ))));
        return [
            'receipt' => self::receipt($payload['TransID']),
            'amount' => self::amount($payload['TransAmount']),
            'account_ref' => is_scalar($payload['BillRefNumber'] ?? null) ? mb_substr(trim((string) $payload['BillRefNumber']), 0, 100) : null,
            'phone' => is_scalar($payload['MSISDN'] ?? null) ? mb_substr((string) $payload['MSISDN'], 0, 100) : null,
            'payer_name' => $name === '' ? null : mb_substr($name, 0, 150),
            'shortcode' => is_scalar($payload['BusinessShortCode'] ?? null) ? mb_substr((string) $payload['BusinessShortCode'], 0, 20) : null,
            'transaction_at' => self::time($payload['TransTime'] ?? null),
        ];
    }

    private static function receipt(mixed $value): ?string
    {
        $code = strtoupper(trim((string) (is_scalar($value) ? $value : '')));
        return preg_match('/^[A-Z0-9]{6,20}$/', $code) === 1 ? $code : null;
    }

    private static function amount(mixed $value): ?string
    {
        if (!is_scalar($value) || !is_numeric((string) $value) || (float) $value <= 0 || (float) $value > 10_000_000) {
            return null;
        }
        return number_format((float) $value, 2, '.', '');
    }

    /** Daraja times are YmdHis in Nairobi time; stored as UTC. */
    private static function time(mixed $value): ?string
    {
        if (!is_scalar($value) || !preg_match('/^\d{14}$/', (string) $value)) {
            return null;
        }
        $local = DateTimeImmutable::createFromFormat('!YmdHis', (string) $value, new DateTimeZone('Africa/Nairobi'));
        return $local === false ? null : $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
