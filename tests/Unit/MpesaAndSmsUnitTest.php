<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Core\Config;
use App\Core\Encrypter;
use App\Mpesa\CallbackParser;
use App\Mpesa\DarajaCredentials;
use App\Services\ReminderService;
use App\Services\SmsService;
use App\Sms\AfricasTalkingSender;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeHttpClient;

/** Pure pieces of phase 2: callback parsing, encryption, SMS sizing, the reminder schedule. */
final class MpesaAndSmsUnitTest extends TestCase
{
    private const KEY = 'base64:dGVzdC1vbmx5LWtleS1ub3QtYS1zZWNyZXQtMDEyMzQ1Njc4OQ==';

    public function testStkCallbackIsParsedAndTimesAreStoredInUtc(): void
    {
        $parsed = CallbackParser::stk(['Body' => ['stkCallback' => [
            'MerchantRequestID' => 'm-1', 'CheckoutRequestID' => 'ws_CO_TEST_1', 'ResultCode' => 0, 'ResultDesc' => 'The service request is processed successfully.',
            'CallbackMetadata' => ['Item' => [
                ['Name' => 'Amount', 'Value' => 2500], ['Name' => 'MpesaReceiptNumber', 'Value' => 'tst000000a'],
                ['Name' => 'TransactionDate', 'Value' => 20261216104500], ['Name' => 'PhoneNumber', 'Value' => 254711000001],
            ]],
        ]]]);
        self::assertNotNull($parsed);
        self::assertSame('0', $parsed['result_code']);
        self::assertSame('TST000000A', $parsed['receipt']);
        self::assertSame('2500.00', $parsed['amount']);
        self::assertSame('2026-12-16 07:45:00', $parsed['transaction_at']);
        self::assertNull(CallbackParser::stk(['Body' => ['nothing' => true]]));
    }

    public function testC2bCallbackIsParsedAndBadValuesDropped(): void
    {
        $parsed = CallbackParser::c2b([
            'TransID' => 'TST000000B', 'TransAmount' => '1500.00', 'BillRefNumber' => ' dd-00001 ', 'MSISDN' => '254799999999',
            'FirstName' => 'Fake', 'MiddleName' => '', 'LastName' => 'Payer', 'BusinessShortCode' => '600000', 'TransTime' => '20261216000500',
        ]);
        self::assertNotNull($parsed);
        self::assertSame('dd-00001', $parsed['account_ref']);
        self::assertSame('Fake Payer', $parsed['payer_name']);
        self::assertSame('2026-12-15 21:05:00', $parsed['transaction_at']);

        $bad = CallbackParser::c2b(['TransID' => 'x', 'TransAmount' => '-5', 'TransTime' => 'yesterday']);
        self::assertNotNull($bad);
        self::assertNull($bad['receipt']);
        self::assertNull($bad['amount']);
        self::assertNull($bad['transaction_at']);
        self::assertNull(CallbackParser::c2b(['Hello' => 'world']));
    }

    public function testEncrypterRoundTripsAndRefusesTamperedValues(): void
    {
        $e = new Encrypter(self::KEY);
        $stored = $e->encrypt('fake-passkey');
        self::assertStringStartsWith(function_exists('sodium_crypto_secretbox') ? 'v1:' : 'v2:', $stored);
        self::assertStringNotContainsString('fake-passkey', $stored);
        self::assertNotSame($stored, $e->encrypt('fake-passkey'), 'Each encryption uses a fresh nonce.');
        self::assertSame('fake-passkey', $e->decrypt($stored));
        self::assertSame($e->hash('abc'), $e->hash('abc'));
        self::assertNotSame($e->hash('abc'), $e->hash('abd'));

        $this->expectException(\RuntimeException::class);
        $e->decrypt(substr($stored, 0, -2) . (str_ends_with($stored, 'AA') ? 'BB' : 'AA'));
    }

    public function testCredentialsNeverShowSecretsWhenDumped(): void
    {
        $c = new DarajaCredentials('sandbox', 'paybill', '600000', null, 'fake-key', 'fake-secret', 'fake-passkey');
        $dump = print_r($c, true);
        self::assertStringNotContainsString('fake-secret', $dump);
        self::assertStringNotContainsString('fake-passkey', $dump);
    }

    public function testSmsSegments(): void
    {
        self::assertSame(1, SmsService::segments(str_repeat('a', 160)));
        self::assertSame(2, SmsService::segments(str_repeat('a', 161)));
        self::assertSame(1, SmsService::segments(str_repeat('ā', 70)));
        self::assertSame(2, SmsService::segments(str_repeat('ā', 71)));
    }

    public function testAfricasTalkingSenderReadsTheResponseWithoutTheNetwork(): void
    {
        $http = new FakeHttpClient(['sandbox.africastalking.com' => FakeHttpClient::json(['SMSMessageData' => ['Message' => 'Sent to 1/1', 'Recipients' => [
            ['statusCode' => 101, 'number' => '+254711000001', 'status' => 'Success', 'cost' => 'KES 0.8000', 'messageId' => 'ATXid_fake'],
        ]]], 201)]);
        $sender = new AfricasTalkingSender($http, new Config(['AT_USERNAME' => 'sandbox', 'AT_API_KEY' => 'fake-api-key', 'AT_ENVIRONMENT' => 'sandbox']));
        $result = $sender->send('254711000001', 'Hello', 'FAKEDS');
        self::assertTrue($result->ok);
        self::assertSame('0.8000', $result->cost);
        self::assertSame('ATXid_fake', $result->providerId);
        self::assertStringNotContainsString('from=', (string) $http->requests[0]['body'], 'The sandbox never sends a sender ID.');

        $unset = (new AfricasTalkingSender($http, new Config([])))->send('254711000001', 'Hello', null);
        self::assertFalse($unset->ok);
        self::assertSame('0.0000', AfricasTalkingSender::cost('nothing'));
    }

    public function testAfricasTalkingSenderExplainsA401(): void
    {
        $http = new FakeHttpClient(['africastalking.com' => new \App\Support\HttpResponse(401, 'The supplied authentication is invalid')]);
        $sender = new AfricasTalkingSender($http, new Config(['AT_USERNAME' => ' sandbox ', 'AT_API_KEY' => 'key', 'AT_ENVIRONMENT' => 'production']));
        $result = $sender->send('254711000001', 'Hello', null);
        self::assertFalse($result->ok);
        self::assertFalse($result->retry, 'A 401 is a config error, retrying cannot help.');
        self::assertStringContainsString('HTTP 401', (string) $result->error);
        self::assertStringContainsString('AT_USERNAME', (string) $result->error);
        self::assertStringContainsString('username=sandbox', (string) $http->requests[0]['body'], 'Whitespace around the username is trimmed.');
    }

    public function testAfricasTalkingSenderExplainsRefusedStatuses(): void
    {
        $http = new FakeHttpClient(['africastalking.com' => FakeHttpClient::json(['SMSMessageData' => ['Recipients' => [
            ['statusCode' => 406, 'number' => '+254711000001', 'status' => 'UserInBlacklist', 'cost' => 'KES 0.0000', 'messageId' => 'None'],
        ]]])]);
        $sender = new AfricasTalkingSender($http, new Config(['AT_USERNAME' => 'u', 'AT_API_KEY' => 'k', 'AT_ENVIRONMENT' => 'production']));
        $result = $sender->send('254711000001', 'Hello', null);
        self::assertFalse($result->ok);
        self::assertStringContainsString('blocked bulk or promo SMS', (string) $result->error);
    }

    public function testReminderScheduleAndStages(): void
    {
        $items = ReminderService::schedule([
            'starts_on' => '2026-12-01', 'plan_code' => 'instalments', 'deposit' => '5000.00', 'instalment_amount' => '4000.00',
            'instalment_count' => 3, 'due_day' => 5,
        ], 1_700_000);
        self::assertSame(['2026-12-01', '2027-01-05', '2027-02-05', '2027-03-05'], array_column($items, 'due_on'));
        self::assertSame([500_000, 900_000, 1_300_000, 1_700_000], array_column($items, 'cumulative'));
        self::assertSame([], ReminderService::schedule(['starts_on' => '2026-12-01', 'plan_code' => 'pay_as_you_go'], 100));

        self::assertSame('due', ReminderService::stage('2027-01-05', '2027-01-03', 2, 3));
        self::assertSame('due', ReminderService::stage('2027-01-05', '2027-01-05', 2, 3));
        self::assertNull(ReminderService::stage('2027-01-05', '2027-01-02', 2, 3));
        self::assertNull(ReminderService::stage('2027-01-05', '2027-01-07', 2, 3));
        self::assertSame('overdue', ReminderService::stage('2027-01-05', '2027-01-08', 2, 3));
        self::assertNull(ReminderService::stage('2027-01-05', '2027-01-30', 2, 3), 'Old overdue instalments are left alone.');
    }
}
