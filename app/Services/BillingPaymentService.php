<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Mpesa\CallbackParser;
use App\Mpesa\DarajaClient;
use App\Mpesa\DarajaException;
use App\Mpesa\PlatformMpesa;
use App\Repositories\BillingCallbackRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Validator;
use Monolog\Logger;
use Throwable;

/**
 * M-Pesa money for subscriptions, paid to the platform's own shortcode: STK pushes from the
 * school's Subscription page, raw callbacks saved first, then placed on an invoice by the
 * billing matcher job (by invoice number, or the school's address for the oldest open
 * invoice). What it can't place waits for platform staff.
 */
final class BillingPaymentService
{
    public const MAX_ATTEMPTS = 5;

    public function __construct(
        private readonly BillingCallbackRepository $callbacks,
        private readonly InvoiceRepository $invoices,
        private readonly SchoolRepository $schools,
        private readonly LookupRepository $lookups,
        private readonly BillingService $billing,
        private readonly PlatformMpesa $platform,
        private readonly DarajaClient $daraja,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly Config $config,
        private readonly Logger $logger,
        private readonly Database $db,
    ) {
    }

    public function isConfigured(): bool
    {
        return $this->platform->credentials() !== null;
    }

    /** Sends the PIN prompt for the balance of one of the current school's open invoices. @param array<string, mixed> $input phone */
    public function push(int $schoolId, int $invoiceId, array $input): int
    {
        $this->auth->require('subscription.pay');
        $invoice = $this->invoices->findOwn($invoiceId) ?? throw HttpException::notFound();
        $v = new Validator($input);
        $phone = $v->phone('phone');
        if ($invoice['status_code'] !== 'open') {
            $v->error('_form', 'This invoice is not open.');
        }
        $v->throwIfFailed();
        $credentials = $this->platform->credentials() ?? throw new ValidationException(['_form' => 'Paying by M-Pesa prompt is not switched on yet. Use the Paybill details on this page.']);
        $urls = $this->platform->callbackUrls() ?? throw new ValidationException(['_form' => 'Paying by M-Pesa prompt is not switched on yet.']);
        $shillings = (int) ceil($this->billing->balanceCents($invoice) / 100);
        $values = [
            'school_id' => $schoolId,
            'invoice_id' => $invoiceId,
            'phone' => (string) $phone,
            'amount' => Money::toDecimal($shillings * 100),
            'requested_by_user_id' => $this->auth->id(),
        ];
        try {
            $response = $this->daraja->stkPush($credentials, (string) $phone, $shillings, (string) $invoice['invoice_no'], 'Subscription', $urls['stk']);
        } catch (DarajaException $e) {
            $this->callbacks->createStk($values + [
                'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
                'result_desc' => mb_substr($e->getMessage(), 0, 255),
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            throw new ValidationException(['_form' => 'M-Pesa did not take the request. Try again, or pay with the Paybill details.']);
        }
        $id = $this->callbacks->createStk($values + [
            'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'pending'),
            'merchant_request_id' => mb_substr($response['merchant_request_id'], 0, 64),
            'checkout_request_id' => mb_substr($response['checkout_request_id'], 0, 64),
        ]);
        $this->audit->record('stk_push', 'invoice', $invoiceId, ['amount' => $values['amount'], 'phone' => $phone, 'billing_stk_id' => $id]);
        return $id;
    }

    /** @return array<string, mixed> */
    public function stk(int $schoolId, int $id): array
    {
        $this->auth->require('subscription.pay');
        return $this->callbacks->stkForSchool($id, $schoolId) ?? throw HttpException::notFound();
    }

    /** Saves a callback to the platform shortcode. 404 for a wrong token, 403 for a sender not allowed, 400 for a bad payload. */
    public function receive(string $type, string $token, string $raw, string $ip): int
    {
        if (!in_array($type, MpesaCallbackService::TYPES, true) || !$this->platform->tokenMatches($token)) {
            throw HttpException::notFound();
        }
        $allowed = array_filter(array_map('trim', explode(',', $this->config->string('MPESA_ALLOWED_IPS'))));
        if ($allowed !== [] && !in_array($ip, $allowed, true)) {
            $this->logger->warning('Billing callback from an address not on MPESA_ALLOWED_IPS', ['ip' => $ip, 'type' => $type]);
            throw new HttpException(403);
        }
        if ($raw === '' || strlen($raw) > 65535) {
            throw new HttpException(400);
        }
        $payload = json_decode($raw, true);
        $fields = is_array($payload) ? ($type === 'stk' ? CallbackParser::stk($payload) : CallbackParser::c2b($payload)) : null;
        if ($fields === null) {
            $this->logger->warning('Billing callback with an unexpected shape', ['type' => $type]);
            throw new HttpException(400);
        }
        $result = [$fields['result_code'] ?? null, $fields['result_desc'] ?? null];
        unset($fields['result_code'], $fields['result_desc']);
        $values = [
            'mpesa_callback_type_id' => $this->lookups->idFor('mpesa_callback_types', $type),
            'payload' => $raw,
            'ip_address' => mb_substr($ip, 0, 45),
        ] + $fields;
        if ($type === 'c2b_validation') {
            $values['processed_at'] = gmdate('Y-m-d H:i:s');
        }
        if ($type === 'stk' && $result[0] !== '0') {
            // Not paid: nothing to place, only the request to close.
            $values['amount'] = null;
        }
        return $this->callbacks->create($values);
    }

    /** The billing matcher job: places every unprocessed callback. @return array{matched: int, review: int, duplicate: int, other: int} */
    public function processPending(): array
    {
        $counts = ['matched' => 0, 'review' => 0, 'duplicate' => 0, 'other' => 0];
        foreach ($this->callbacks->unprocessedAcrossSchools(200, self::MAX_ATTEMPTS) as $callback) {
            $id = (int) $callback['id'];
            $this->callbacks->updateAcrossSchools($id, ['attempts' => (int) $callback['attempts'] + 1]);
            try {
                $outcome = $this->db->transaction(fn (): string => $this->process($callback));
                $counts[$outcome]++;
            } catch (Throwable $e) {
                $this->callbacks->updateAcrossSchools($id, ['error' => mb_substr($e->getMessage(), 0, 255)]);
                $this->logger->error('Billing callback could not be placed', ['billing_callback_id' => $id, 'exception' => $e]);
            }
        }
        return $counts;
    }

    /** @param array<string, mixed> $callback */
    private function process(array $callback): string
    {
        $id = (int) $callback['id'];
        $now = gmdate('Y-m-d H:i:s');
        $invoice = null;
        $method = 'mpesa_stk';
        if ($callback['type_code'] === 'stk') {
            $payload = json_decode((string) $callback['payload'], true);
            $parsed = is_array($payload) ? CallbackParser::stk($payload) : null;
            $request = $this->callbacks->stkByCheckoutAcrossSchools((string) $callback['checkout_request_id']);
            if ($request === null || $parsed === null) {
                $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'needs_review' => $callback['amount'] === null ? 0 : 1, 'error' => 'No STK request with that checkout id.']);
                return $callback['amount'] === null ? 'other' : 'review';
            }
            $paid = $parsed['result_code'] === '0';
            $paidId = $this->lookups->idFor('mpesa_stk_statuses', 'paid');
            // One STK request pays once, for the amount asked and with an M-Pesa code.
            // Anything else waits for platform staff instead of crediting on its own.
            $problem = match (true) {
                !$paid => null,
                (int) $request['mpesa_stk_status_id'] === $paidId => 'This STK request was already paid; a second result came for it.',
                $callback['receipt'] === null => 'The STK result has no M-Pesa code.',
                Money::toCents((string) ($callback['amount'] ?? '0')) !== Money::toCents((string) $request['amount']) => 'The amount paid does not match the amount asked for.',
                default => null,
            };
            if ($problem !== null) {
                $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'needs_review' => 1, 'invoice_id' => (int) $request['invoice_id'], 'error' => $problem]);
                return 'review';
            }
            if (!$paid && (int) $request['mpesa_stk_status_id'] === $paidId) {
                // A late failure never undoes a payment that already came in.
                $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'invoice_id' => (int) $request['invoice_id']]);
                return 'other';
            }
            $this->callbacks->updateStkAcrossSchools((int) $request['id'], [
                'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', $paid ? 'paid' : 'failed'),
                'result_code' => mb_substr($parsed['result_code'], 0, 10),
                'result_desc' => $parsed['result_desc'],
                'completed_at' => $now,
            ]);
            if (!$paid) {
                $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'invoice_id' => (int) $request['invoice_id']]);
                return 'other';
            }
            $invoice = $this->invoices->findAcrossSchools((int) $request['invoice_id']);
        } else {
            $method = $this->platform->shortcodeType() === 'till' ? 'mpesa_till' : 'mpesa_paybill';
            $invoice = $this->invoiceForReference((string) ($callback['account_ref'] ?? ''));
        }

        $receipt = $callback['receipt'] === null ? null : (string) $callback['receipt'];
        if ($receipt !== null && $this->invoices->receiptUsedAcrossSchools($receipt)) {
            $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'is_duplicate' => 1]);
            return 'duplicate';
        }
        $cents = (int) Money::toCents($callback['amount'] ?? '0');
        if ($invoice !== null && $invoice['status_code'] !== 'open') {
            // Paid already (or void): the next open invoice of the same school, if any.
            $invoice = $this->invoices->openForSchoolAcrossSchools((int) $invoice['school_id'])[0] ?? null;
        }
        if ($invoice === null || $cents <= 0) {
            $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'needs_review' => 1]);
            return 'review';
        }
        $this->billing->recordPayment((int) $invoice['id'], $cents, $method, $receipt, null, null, $id, null, $callback['transaction_at'] ?? null);
        $this->callbacks->updateAcrossSchools($id, ['processed_at' => $now, 'is_matched' => 1, 'invoice_id' => (int) $invoice['id'], 'error' => null]);
        return 'matched';
    }

    /** The invoice a Paybill account number means: an invoice number, or a school's address (its oldest open invoice). @return array<string, mixed>|null */
    private function invoiceForReference(string $reference): ?array
    {
        $compact = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $reference));
        if ($compact === '') {
            return null;
        }
        $invoice = $this->invoices->findByNumberAcrossSchools($compact);
        if ($invoice !== null) {
            return $invoice;
        }
        $school = $this->schools->findBySlugForTenantResolution(strtolower(trim($reference)));
        return $school === null ? null : ($this->invoices->openForSchoolAcrossSchools((int) $school['id'])[0] ?? null);
    }

    /** Platform staff placing a payment the job could not. */
    public function match(int $callbackId, string $invoiceNo, string $note): void
    {
        $this->auth->require('platform.payments.match');
        $callback = $this->callbacks->findAcrossSchools($callbackId) ?? throw HttpException::notFound();
        if ((int) $callback['needs_review'] !== 1 || (int) $callback['is_matched'] === 1) {
            throw new ValidationException(['_form' => 'This payment is not waiting for review.']);
        }
        $invoice = $this->invoices->findByNumberAcrossSchools(strtoupper(trim($invoiceNo)));
        if ($invoice === null || $invoice['status_code'] !== 'open') {
            throw new ValidationException(['invoice_no' => 'Enter the number of an open invoice.']);
        }
        if ($callback['receipt'] !== null && $this->invoices->receiptUsedAcrossSchools((string) $callback['receipt'])) {
            throw new ValidationException(['_form' => 'That M-Pesa receipt is already recorded.']);
        }
        $method = $callback['type_code'] === 'stk' ? 'mpesa_stk' : ($this->platform->shortcodeType() === 'till' ? 'mpesa_till' : 'mpesa_paybill');
        $this->billing->recordPayment((int) $invoice['id'], (int) Money::toCents($callback['amount'] ?? '0'), $method, $callback['receipt'] === null ? null : (string) $callback['receipt'], null, $note === '' ? null : $note, $callbackId, $this->auth->id(), $callback['transaction_at'] ?? null);
        $this->callbacks->updateAcrossSchools($callbackId, [
            'is_matched' => 1, 'needs_review' => 0, 'invoice_id' => (int) $invoice['id'],
            'reviewed_by_user_id' => $this->auth->id(), 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'review_note' => $note === '' ? null : mb_substr($note, 0, 255),
        ]);
        $this->audit->record('match', 'billing_callback', $callbackId, ['invoice_no' => $invoice['invoice_no']], null);
    }

    /** Platform staff setting aside money that isn't a subscription payment (refunded, wrong shortcode). */
    public function dismiss(int $callbackId, string $note): void
    {
        $this->auth->require('platform.payments.match');
        $callback = $this->callbacks->findAcrossSchools($callbackId) ?? throw HttpException::notFound();
        if ((int) $callback['needs_review'] !== 1) {
            throw new ValidationException(['_form' => 'This payment is not waiting for review.']);
        }
        if (trim($note) === '') {
            throw new ValidationException(['note' => 'Say why it is set aside.']);
        }
        $this->callbacks->updateAcrossSchools($callbackId, [
            'needs_review' => 0, 'reviewed_by_user_id' => $this->auth->id(), 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'review_note' => mb_substr(trim($note), 0, 255),
        ]);
        $this->audit->record('dismiss', 'billing_callback', $callbackId, ['note' => $note], null);
    }

    public static function maskPhone(?string $phone): string
    {
        $normal = $phone === null ? null : Phone::normalise($phone);
        return $normal === null ? (string) $phone : substr($normal, 0, 6) . '***' . substr($normal, -3);
    }
}
