<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Repositories\LookupRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\SmsLogRepository;
use App\Sms\SmsSender;
use App\Support\Money;
use App\Support\Phone;

/**
 * Every SMS goes through here: it is queued in sms_log first (so nothing is
 * sent twice and every message is costed per school), then the SMS job sends
 * it through the configured SmsSender.
 */
final class SmsService
{
    public const MAX_ATTEMPTS = 3;

    public function __construct(
        private readonly SmsLogRepository $log,
        private readonly PaymentRepository $payments,
        private readonly LookupRepository $lookups,
        private readonly SettingsService $settings,
        private readonly TenantContext $tenant,
        private readonly SmsSender $sender,
        private readonly Config $config,
        private readonly Auth $auth,
    ) {
    }

    /**
     * Queues a message; returns its id, or null when the phone is not a mobile number or the dedupe key was used.
     * A message that carries a secret gives $maskedMessage: the log keeps only that once the message has left.
     */
    public function queue(string $type, string $phone, string $message, ?string $subjectType = null, ?int $subjectId = null, ?string $dedupeKey = null, ?int $branchId = null, ?string $maskedMessage = null): ?int
    {
        $phone = Phone::normalise($phone);
        if ($phone === null) {
            return null;
        }
        $message = trim(preg_replace('/\s+/', ' ', $message) ?? '');
        return $this->log->queue([
            'branch_id' => $branchId,
            'sms_type_id' => $this->lookups->idFor('sms_types', $type),
            'sms_status_id' => $this->lookups->idFor('sms_statuses', 'queued'),
            'phone' => $phone,
            'message' => $message,
            'masked_message' => $maskedMessage === null ? null : trim(preg_replace('/\s+/', ' ', $maskedMessage) ?? ''),
            'sender_id' => $this->senderId(),
            'segments' => self::segments($message),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'dedupe_key' => $dedupeKey,
            'queued_by_user_id' => $this->auth->id(),
        ]);
    }

    /** Queues the receipt SMS for a payment, once, when receipts are switched on. */
    public function queueReceipt(int $paymentId, bool $resend = false): ?int
    {
        if (!$resend && $this->settings->all()['sms_receipts_enabled'] !== '1') {
            return null;
        }
        $payment = $this->payments->find($paymentId);
        if ($payment === null) {
            return null;
        }
        $balanceCents = (int) Money::toCents($payment['enrolment_balance']);
        $balance = $balanceCents > 0
            ? 'Balance ' . Money::format($payment['enrolment_balance']) . '.'
            : ($balanceCents < 0 ? 'Credit ' . Money::format(Money::toDecimal(-$balanceCents)) . '.' : 'Fully paid.');
        $message = sprintf(
            '%s: We received %s for %s, %s. Receipt %s. %s Thank you.',
            $this->schoolName(),
            Money::format($payment['amount']),
            $payment['first_name'],
            $payment['learner_no'],
            $payment['receipt_no'],
            $balance,
        );
        $key = 'receipt:' . $paymentId . ($resend ? ':' . bin2hex(random_bytes(4)) : '');
        return $this->queue('receipt', (string) $payment['phone'], $message, 'payment', $paymentId, $key, (int) $payment['branch_id']);
    }

    /** Resend asked for by staff (payments.resend_receipt). */
    public function resendReceipt(int $paymentId): void
    {
        $payment = $this->payments->find($paymentId) ?? throw HttpException::notFound();
        $this->auth->requireInBranch('payments.resend_receipt', (int) $payment['branch_id']);
        if ($this->queueReceipt($paymentId, true) === null) {
            throw new \App\Core\ValidationException(['_form' => "The learner's phone number can't take SMS."]);
        }
    }

    /** Sends one queued message (called by the SMS job inside its school). Returns the status code it ended in. */
    public function deliver(int $id): string
    {
        $sms = $this->log->find($id);
        if ($sms === null || $sms['status_code'] !== 'queued') {
            return (string) ($sms['status_code'] ?? 'missing');
        }
        $attempts = (int) $sms['attempts'] + 1;
        if (!$this->log->claim($id, $attempts - 1, $this->lookups->idFor('sms_statuses', 'queued'))) {
            return 'claimed';
        }
        $result = $this->sender->send((string) $sms['phone'], (string) $sms['message'], $sms['sender_id'] === null ? null : (string) $sms['sender_id']);
        // Once the message has left (or failed for good), keep only the masked copy of a secret.
        $hide = $sms['masked_message'] !== null ? ['message' => $sms['masked_message'], 'masked_message' => null] : [];
        if ($result->ok) {
            $this->log->update($id, $hide + [
                'sms_status_id' => $this->lookups->idFor('sms_statuses', 'sent'),
                'provider' => $this->sender->name(),
                'provider_id' => $result->providerId === null ? null : mb_substr($result->providerId, 0, 100),
                'cost' => $result->cost,
                'attempts' => $attempts,
                'error' => null,
                'sent_at' => gmdate('Y-m-d H:i:s'),
            ]);
            return 'sent';
        }
        $status = $result->retry && $attempts < self::MAX_ATTEMPTS ? 'queued' : 'failed';
        $this->log->update($id, ($status === 'failed' ? $hide : []) + [
            'sms_status_id' => $this->lookups->idFor('sms_statuses', $status),
            'provider' => $this->sender->name(),
            'attempts' => $attempts,
            'error' => mb_substr((string) $result->error, 0, 255),
        ]);
        return $status;
    }

    /**
     * Sends a test SMS through the real queue and provider, straight away, so
     * the setup can be checked without waiting for the cron. Returns the
     * failure text, or null when the provider accepted it.
     */
    public function testNow(string $phone): ?string
    {
        $id = $this->queue('other', $phone, $this->schoolName() . ': DerevaDesk test message. If you can read this, SMS is working.');
        if ($id === null) {
            return 'Enter a mobile number like 0712 345 678.';
        }
        $status = $this->deliver($id);
        if ($status === 'sent') {
            return null;
        }
        $error = trim((string) (($this->log->find($id) ?? [])['error'] ?? ''));
        return $error !== '' ? $error : "The provider didn't take it.";
    }

    public function schoolName(): string
    {
        $name = trim($this->settings->all()['sms_school_name']);
        return $name !== '' ? $name : (string) $this->tenant->school()['name'];
    }

    private function senderId(): ?string
    {
        $id = trim($this->config->string('SMS_SENDER_ID'));
        return $id === '' ? null : mb_substr($id, 0, 20);
    }

    /** SMS parts the message takes (GSM 160/153; anything else 70/67). */
    public static function segments(string $message): int
    {
        $length = mb_strlen($message);
        $gsm = preg_match('/^[\x0A\x0D\x20-\x7E£¥èéùìòÇØøÅåΔ_ΦΓΛΩΠΨΣΘΞÆæßÉ¤¡ÄÖÑÜ§¿äöñüà€]*$/u', $message) === 1;
        [$single, $multi] = $gsm ? [160, 153] : [70, 67];
        return max(1, $length <= $single ? 1 : (int) ceil($length / $multi));
    }
}
