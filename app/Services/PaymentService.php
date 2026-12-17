<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\CounterRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\RefundRepository;
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Validator;

/**
 * Payments recorded by hand (cash, bank, or M-Pesa entered from the message),
 * receipts, and reversals. The enrolment balance moves in the same transaction.
 */
final class PaymentService
{
    /** Methods staff can record by hand; STK payments only arrive from M-Pesa. */
    public const MANUAL_METHODS = ['cash', 'bank', 'mpesa_paybill', 'mpesa_till'];

    public function __construct(
        private readonly Database $db,
        private readonly PaymentRepository $payments,
        private readonly EnrolmentRepository $enrolments,
        private readonly CounterRepository $counters,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly LocalTime $time,
        private readonly RefundRepository $refunds,
        private readonly SmsService $sms,
    ) {
    }

    /** @return list<array{value: int, label: string}> */
    public function methodOptions(): array
    {
        return array_values(array_filter(
            $this->lookups->options('payment_methods'),
            fn (array $o): bool => in_array($this->lookups->codeFor('payment_methods', $o['value']), self::MANUAL_METHODS, true),
        ));
    }

    /** @return list<array{value: int, label: string}> */
    public function feeTypeOptions(): array
    {
        return $this->lookups->options('payment_fee_types');
    }

    /** @return array<string, mixed> */
    public function find(int $id, string $permission = 'payments.view'): array
    {
        $payment = $this->payments->find($id);
        if ($payment === null || !$this->auth->canInBranch('payments.view', (int) $payment['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch($permission, (int) $payment['branch_id']);
        return $payment;
    }

    /** @param array<string, mixed> $input */
    public function record(int $enrolmentId, array $input): int
    {
        $enrolment = $this->enrolments->find($enrolmentId);
        if ($enrolment === null || !$this->auth->canInBranch('learners.view', (int) $enrolment['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch('payments.record', (int) $enrolment['branch_id']);

        $v = new Validator($input);
        $amount = $v->money('amount', 'an amount', true, 100);
        $methodId = $v->choice('payment_method_id', 'how they paid', array_column($this->methodOptions(), 'value'));
        $methodCode = $this->lookups->codeFor('payment_methods', $methodId);
        $feeTypeId = $v->choice('fee_type_id', 'what the payment is for', array_column($this->feeTypeOptions(), 'value'), false);
        $reference = $v->text('reference', 'a reference', false, 100);
        $note = $v->text('note', 'a note', false, 255);
        $paidAtLocal = $v->raw('paid_at') === '' ? $this->time->nowLocalInput() : $v->raw('paid_at');
        $paidAt = $this->time->toUtc($paidAtLocal);
        if ($paidAt === null) {
            $v->error('paid_at', 'Enter when they paid, as a date and time.');
        } elseif ($paidAt > gmdate('Y-m-d H:i:s', time() + 300)) {
            $v->error('paid_at', "The payment time can't be in the future.");
        }
        $mpesaReceipt = null;
        if (in_array($methodCode, ['mpesa_paybill', 'mpesa_till'], true)) {
            $code = strtoupper((string) $reference);
            if (!preg_match('/^[A-Z0-9]{10}$/', $code)) {
                $v->error('reference', 'Enter the 10-character M-Pesa code from the message, like SLK4H7XQ2B.');
            } else {
                $mpesaReceipt = $code;
                $reference = $code;
            }
        }
        $v->throwIfFailed();

        $id = $this->db->transaction(function () use ($enrolmentId, $enrolment, $amount, $methodId, $feeTypeId, $reference, $note, $paidAt, $mpesaReceipt): int {
            $locked = $this->enrolments->lockForUpdate($enrolmentId) ?? throw HttpException::notFound();
            $balance = (int) Money::toCents($locked['balance']);
            if ($amount > $balance) {
                throw ValidationException::single('amount', $balance <= 0
                    ? 'This enrolment is fully paid.'
                    : 'That is more than the balance of ' . Money::format(Money::toDecimal($balance)) . '.');
            }
            if ($mpesaReceipt !== null && $this->payments->mpesaReceiptExists($mpesaReceipt)) {
                throw ValidationException::single('reference', 'This M-Pesa code is already recorded.');
            }
            $receiptNo = 'RCT-' . str_pad((string) $this->counters->next('receipt_no'), 6, '0', STR_PAD_LEFT);
            $id = $this->payments->create([
                'branch_id' => (int) $enrolment['branch_id'],
                'enrolment_id' => $enrolmentId,
                'receipt_no' => $receiptNo,
                'amount' => Money::toDecimal($amount),
                'payment_method_id' => $methodId,
                'fee_type_id' => $feeTypeId,
                'payment_status_id' => $this->lookups->idFor('payment_statuses', 'recorded'),
                'mpesa_receipt' => $mpesaReceipt,
                'reference' => $reference,
                'note' => $note,
                'paid_at' => $paidAt,
                'match_method_id' => $this->lookups->idFor('match_methods', 'manual'),
                'matched_by_user_id' => $this->auth->id(),
                'recorded_by_user_id' => $this->auth->id(),
            ]);
            $this->enrolments->adjustBalance($enrolmentId, '-' . Money::toDecimal($amount));
            $this->audit->record('create', 'payment', $id, ['receipt_no' => $receiptNo, 'amount' => Money::toDecimal($amount), 'enrolment_id' => $enrolmentId]);
            return $id;
        });
        $this->sms->queueReceipt($id);
        return $id;
    }

    /**
     * Records money that came in through M-Pesa (matcher job or a manual match).
     * Call inside a transaction. No permission check here: the caller decides.
     * M-Pesa money can't be refused, so it may take the balance below zero (a credit).
     */
    public function recordMpesa(int $enrolmentId, string $amount, string $methodCode, string $matchCode, string $receipt, string $paidAt, ?int $matchedBy, ?string $note = null): int
    {
        $enrolment = $this->enrolments->lockForUpdate($enrolmentId) ?? throw HttpException::notFound();
        $receiptNo = 'RCT-' . str_pad((string) $this->counters->next('receipt_no'), 6, '0', STR_PAD_LEFT);
        $id = $this->payments->create([
            'branch_id' => (int) $enrolment['branch_id'],
            'enrolment_id' => $enrolmentId,
            'receipt_no' => $receiptNo,
            'amount' => $amount,
            'payment_method_id' => $this->lookups->idFor('payment_methods', $methodCode),
            'fee_type_id' => $this->lookups->idFor('payment_fee_types', 'tuition'),
            'payment_status_id' => $this->lookups->idFor('payment_statuses', 'recorded'),
            'mpesa_receipt' => $receipt,
            'reference' => $receipt,
            'note' => $note,
            'paid_at' => $paidAt,
            'match_method_id' => $this->lookups->idFor('match_methods', $matchCode),
            'matched_by_user_id' => $matchedBy,
            'recorded_by_user_id' => $matchedBy,
        ]);
        $this->enrolments->adjustBalance($enrolmentId, '-' . $amount);
        $this->audit->record('create', 'payment', $id, ['receipt_no' => $receiptNo, 'amount' => $amount, 'enrolment_id' => $enrolmentId, 'mpesa_receipt' => $receipt, 'matched_by' => $matchCode]);
        $this->sms->queueReceipt($id);
        return $id;
    }

    /**
     * Records a deposit taken at the office (cash, bank) for an online
     * application being admitted. Call inside a transaction. No permission
     * check here: the caller decides.
     */
    public function recordOffice(int $enrolmentId, string $amount, string $paidAt, ?int $recordedBy, ?string $note = null): int
    {
        $enrolment = $this->enrolments->lockForUpdate($enrolmentId) ?? throw HttpException::notFound();
        $receiptNo = 'RCT-' . str_pad((string) $this->counters->next('receipt_no'), 6, '0', STR_PAD_LEFT);
        $id = $this->payments->create([
            'branch_id' => (int) $enrolment['branch_id'],
            'enrolment_id' => $enrolmentId,
            'receipt_no' => $receiptNo,
            'amount' => $amount,
            'payment_method_id' => $this->lookups->idFor('payment_methods', 'cash'),
            'fee_type_id' => $this->lookups->idFor('payment_fee_types', 'tuition'),
            'payment_status_id' => $this->lookups->idFor('payment_statuses', 'recorded'),
            'note' => $note,
            'paid_at' => $paidAt,
            'match_method_id' => $this->lookups->idFor('match_methods', 'manual'),
            'matched_by_user_id' => $recordedBy,
            'recorded_by_user_id' => $recordedBy,
        ]);
        $this->enrolments->adjustBalance($enrolmentId, '-' . $amount);
        $this->audit->record('create', 'payment', $id, ['receipt_no' => $receiptNo, 'amount' => $amount, 'enrolment_id' => $enrolmentId]);
        $this->sms->queueReceipt($id);
        return $id;
    }

    /** @return list<array{value: int, label: string}> */
    public function refundMethodOptions(): array
    {
        return $this->lookups->options('refund_methods');
    }

    /**
     * Gives money back against a payment. Partial refunds add up to the payment;
     * a payment refunded in full moves to the refunded status. The balance goes up.
     *
     * @param array<string, mixed> $input
     */
    public function refund(int $id, array $input): int
    {
        $payment = $this->find($id, 'payments.refund');
        $v = new Validator($input);
        $amount = $v->money('amount', 'the amount to refund', true, 100);
        $methodId = $v->choice('refund_method_id', 'how the money went back', array_column($this->refundMethodOptions(), 'value'));
        $reference = $v->text('reference', 'a reference', false, 100);
        $reason = $v->text('reason', 'why you are refunding', true, 255);
        $refundedAtLocal = $v->raw('refunded_at') === '' ? $this->time->nowLocalInput() : $v->raw('refunded_at');
        $refundedAt = $this->time->toUtc($refundedAtLocal);
        if ($refundedAt === null) {
            $v->error('refunded_at', 'Enter when the money went back, as a date and time.');
        } elseif ($refundedAt > gmdate('Y-m-d H:i:s', time() + 300)) {
            $v->error('refunded_at', "The refund time can't be in the future.");
        }
        $v->throwIfFailed();

        return $this->db->transaction(function () use ($id, $payment, $amount, $methodId, $reference, $reason, $refundedAt): int {
            $locked = $this->payments->lockForUpdate($id) ?? throw HttpException::notFound();
            if ((int) $locked['payment_status_id'] !== $this->lookups->idFor('payment_statuses', 'recorded')) {
                throw new ValidationException(['_form' => 'Only a recorded payment can be refunded.']);
            }
            $this->enrolments->lockForUpdate((int) $locked['enrolment_id']);
            $left = (int) Money::toCents($locked['amount']) - (int) Money::toCents($this->refunds->totalForPayment($id));
            if ($amount > $left) {
                throw ValidationException::single('amount', 'You can refund at most ' . Money::format(Money::toDecimal($left)) . ' on this payment.');
            }
            $refundId = $this->refunds->create([
                'branch_id' => (int) $locked['branch_id'],
                'payment_id' => $id,
                'enrolment_id' => (int) $locked['enrolment_id'],
                'amount' => Money::toDecimal($amount),
                'refund_method_id' => $methodId,
                'reference' => $reference,
                'reason' => $reason,
                'refunded_at' => $refundedAt,
                'refunded_by_user_id' => $this->auth->id(),
            ]);
            if ($amount === $left) {
                $this->payments->update($id, ['payment_status_id' => $this->lookups->idFor('payment_statuses', 'refunded')]);
            }
            $this->enrolments->adjustBalance((int) $locked['enrolment_id'], Money::toDecimal($amount));
            $this->audit->record('refund', 'payment', $id, ['receipt_no' => $payment['receipt_no'], 'amount' => Money::toDecimal($amount), 'reason' => $reason, 'refund_id' => $refundId]);
            return $refundId;
        });
    }

    public function reverse(int $id, string $reason): void
    {
        $payment = $this->find($id, 'payments.reverse');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::single('reason', 'Say why you are reversing this payment (up to 255 characters).');
        }
        $this->db->transaction(function () use ($id, $payment, $reason): void {
            $locked = $this->payments->lockForUpdate($id) ?? throw HttpException::notFound();
            if ((int) $locked['payment_status_id'] !== $this->lookups->idFor('payment_statuses', 'recorded')) {
                throw new ValidationException(['_form' => 'Only a recorded payment can be reversed.']);
            }
            if ((int) Money::toCents($this->refunds->totalForPayment($id)) > 0) {
                throw new ValidationException(['_form' => 'Part of this payment was refunded, so it can no longer be reversed.']);
            }
            $this->enrolments->lockForUpdate((int) $locked['enrolment_id']);
            $this->payments->update($id, [
                'payment_status_id' => $this->lookups->idFor('payment_statuses', 'reversed'),
                'reversed_at' => gmdate('Y-m-d H:i:s'),
                'reversed_by_user_id' => $this->auth->id(),
                'reversal_reason' => $reason,
            ]);
            $this->enrolments->adjustBalance((int) $locked['enrolment_id'], (string) $locked['amount']);
            $this->audit->record('reverse', 'payment', $id, ['receipt_no' => $payment['receipt_no'], 'amount' => $locked['amount'], 'reason' => $reason]);
        });
    }

    public function updateReference(int $id, string $reference): void
    {
        $payment = $this->find($id, 'payments.edit_reference');
        $reference = trim($reference);
        if (mb_strlen($reference) > 100) {
            throw ValidationException::single('reference', 'A reference can be at most 100 characters.');
        }
        if ($payment['mpesa_receipt'] !== null) {
            throw ValidationException::single('reference', "An M-Pesa payment's reference is its M-Pesa code and can't change.");
        }
        $this->payments->update($id, ['reference' => $reference === '' ? null : $reference]);
        $this->audit->record('update', 'payment', $id, ['reference' => [$payment['reference'], $reference]]);
    }
}
