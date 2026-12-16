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
use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Validator;

/**
 * Payments recorded by hand (cash, bank, or M-Pesa entered from the message),
 * receipts, and reversals. The enrolment balance moves in the same transaction.
 */
final class PaymentService
{
    /** Methods staff can record by hand; STK payments arrive from M-Pesa in phase 3. */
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

        return $this->db->transaction(function () use ($enrolmentId, $enrolment, $amount, $methodId, $reference, $note, $paidAt, $mpesaReceipt): int {
            $locked = $this->enrolments->lockForUpdate($enrolmentId) ?? throw HttpException::notFound();
            $balance = (int) Money::toCents($locked['balance']);
            if ($amount > $balance) {
                throw ValidationException::single('amount', $balance <= 0
                    ? 'This enrolment is fully paid.'
                    : 'That is more than the balance of ' . Money::format(Money::toDecimal($balance)) . '.');
            }
            if ($mpesaReceipt !== null && $this->db->value('SELECT 1 FROM payments WHERE mpesa_receipt = ?', [$mpesaReceipt]) !== null) {
                throw ValidationException::single('reference', 'This M-Pesa code is already recorded.');
            }
            $receiptNo = 'RCT-' . str_pad((string) $this->counters->next('receipt_no'), 6, '0', STR_PAD_LEFT);
            $id = $this->payments->create([
                'branch_id' => (int) $enrolment['branch_id'],
                'enrolment_id' => $enrolmentId,
                'receipt_no' => $receiptNo,
                'amount' => Money::toDecimal($amount),
                'payment_method_id' => $methodId,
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
                throw new ValidationException(['_form' => 'This payment was already reversed.']);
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
