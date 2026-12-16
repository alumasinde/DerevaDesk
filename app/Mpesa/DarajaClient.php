<?php

declare(strict_types=1);

namespace App\Mpesa;

use App\Core\Config;
use App\Support\HttpClient;
use DateTimeImmutable;
use DateTimeZone;

/**
 * Safaricom Daraja API: OAuth token, STK push (Lipa na M-Pesa Online) and C2B
 * URL registration. Base URLs come from .env so tests and sandbox never touch
 * production by accident. Each school calls with its own credentials.
 */
final class DarajaClient
{
    /** @var array<string, array{token: string, expires: int}> */
    private array $tokens = [];

    public function __construct(private readonly HttpClient $http, private readonly Config $config)
    {
    }

    public function baseUrl(string $environment): string
    {
        return rtrim($environment === 'production'
            ? $this->config->string('MPESA_PRODUCTION_URL', 'https://api.safaricom.co.ke')
            : $this->config->string('MPESA_SANDBOX_URL', 'https://sandbox.safaricom.co.ke'), '/');
    }

    public function token(DarajaCredentials $c): string
    {
        $cacheKey = $c->environment . ':' . hash('sha256', $c->consumerKey);
        $cached = $this->tokens[$cacheKey] ?? null;
        if ($cached !== null && $cached['expires'] > time() + 30) {
            return $cached['token'];
        }
        $response = $this->http->request('GET', $this->baseUrl($c->environment) . '/oauth/v1/generate?grant_type=client_credentials', [
            'Authorization' => 'Basic ' . base64_encode($c->consumerKey . ':' . $c->consumerSecret),
            'Accept' => 'application/json',
        ], null, $this->timeout());
        $data = $response->json();
        if (!$response->ok() || !is_string($data['access_token'] ?? null)) {
            throw new DarajaException($response->error !== null
                ? 'Could not reach M-Pesa: ' . $response->error
                : 'M-Pesa did not accept the consumer key and secret (HTTP ' . $response->status . ').');
        }
        $this->tokens[$cacheKey] = ['token' => $data['access_token'], 'expires' => time() + (int) ($data['expires_in'] ?? 3599)];
        return $data['access_token'];
    }

    /**
     * Sends the PIN prompt to the payer's phone.
     *
     * @return array{merchant_request_id: string, checkout_request_id: string, description: string}
     */
    public function stkPush(DarajaCredentials $c, string $phone, int $wholeShillings, string $accountRef, string $description, string $callbackUrl): array
    {
        if ($c->passkey === null || $c->passkey === '') {
            throw new DarajaException('Add the Lipa na M-Pesa passkey in M-Pesa settings before sending STK pushes.');
        }
        $timestamp = (new DateTimeImmutable('now', new DateTimeZone('Africa/Nairobi')))->format('YmdHis');
        $body = [
            'BusinessShortCode' => $c->shortcode,
            'Password' => base64_encode($c->shortcode . $c->passkey . $timestamp),
            'Timestamp' => $timestamp,
            'TransactionType' => $c->isTill() ? 'CustomerBuyGoodsOnline' : 'CustomerPayBillOnline',
            'Amount' => $wholeShillings,
            'PartyA' => $phone,
            'PartyB' => $c->isTill() ? (string) $c->tillNumber : $c->shortcode,
            'PhoneNumber' => $phone,
            'CallBackURL' => $callbackUrl,
            'AccountReference' => mb_substr($accountRef, 0, 12),
            'TransactionDesc' => mb_substr($description, 0, 13),
        ];
        $data = $this->post($c, '/mpesa/stkpush/v1/processrequest', $body);
        if ((string) ($data['ResponseCode'] ?? '') !== '0' || !is_string($data['CheckoutRequestID'] ?? null)) {
            throw new DarajaException('M-Pesa refused the request: ' . self::describe($data));
        }
        return [
            'merchant_request_id' => (string) ($data['MerchantRequestID'] ?? ''),
            'checkout_request_id' => $data['CheckoutRequestID'],
            'description' => (string) ($data['CustomerMessage'] ?? $data['ResponseDescription'] ?? ''),
        ];
    }

    /** Tells M-Pesa where to send Paybill/Till payments for this shortcode. */
    public function registerUrls(DarajaCredentials $c, string $confirmationUrl, string $validationUrl): string
    {
        $data = $this->post($c, '/mpesa/c2b/v1/registerurl', [
            'ShortCode' => $c->shortcode,
            'ResponseType' => 'Completed',
            'ConfirmationURL' => $confirmationUrl,
            'ValidationURL' => $validationUrl,
        ]);
        $code = (string) ($data['ResponseCode'] ?? $data['ResponseDescription'] ?? '');
        if (!in_array($code, ['0', '00000000'], true) && stripos((string) ($data['ResponseDescription'] ?? ''), 'success') === false) {
            throw new DarajaException('M-Pesa did not register the URLs: ' . self::describe($data));
        }
        return (string) ($data['ResponseDescription'] ?? 'Registered');
    }

    /**
     * @param array<string, mixed> $body
     * @return array<string, mixed>
     */
    private function post(DarajaCredentials $c, string $path, array $body): array
    {
        $response = $this->http->request('POST', $this->baseUrl($c->environment) . $path, [
            'Authorization' => 'Bearer ' . $this->token($c),
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ], (string) json_encode($body, JSON_UNESCAPED_SLASHES), $this->timeout());
        if ($response->error !== null) {
            throw new DarajaException('Could not reach M-Pesa: ' . $response->error);
        }
        $data = $response->json();
        if (!$response->ok() && $data === []) {
            throw new DarajaException('M-Pesa answered with HTTP ' . $response->status . '.');
        }
        return $data;
    }

    /** @param array<string, mixed> $data */
    private static function describe(array $data): string
    {
        $text = (string) ($data['errorMessage'] ?? $data['ResponseDescription'] ?? $data['CustomerMessage'] ?? 'no reason given');
        return mb_substr(trim(strip_tags($text)), 0, 200);
    }

    private function timeout(): int
    {
        return max(5, $this->config->int('MPESA_HTTP_TIMEOUT', 20));
    }
}
