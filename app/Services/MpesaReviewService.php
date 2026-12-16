<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\MpesaCredentialRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\RefundRepository;
use App\Support\Money;

/**
 * Staff work on M-Pesa money the matcher could not place: match it to an
 * enrolment, mark it as not school fees, or undo a wrong match. All audited.
 */
final class MpesaReviewService
{
    public function __construct(
        private readonly Database $db,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly EnrolmentRepository $enrolments,
        private readonly PaymentRepository $payments,
        private readonly RefundRepository $refunds,
        private readonly LookupRepository $lookups,
        private readonly PaymentService $paymentService,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly MpesaCredentialRepository $credentials,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $callback = $this->callbacks->find($id);
        if ($callback === null || !in_array($callback['type_code'], ['stk', 'c2b_confirmation'], true)) {
            throw HttpException::notFound();
        }
        return $callback;
    }

    public function match(int $callbackId, int $enrolmentId): int
    {
        $enrolment = $this->enrolments->find($enrolmentId);
        if ($enrolment === null || !$this->auth->canInBranch('learners.view', (int) $enrolment['branch_id'])) {
            throw ValidationException::single('enrolment_id', 'Pick one of the learner\'s enrolments.');
        }
        $this->auth->requireInBranch('mpesa.match', (int) $enrolment['branch_id']);
        return $this->db->transaction(function () use ($callbackId, $enrolmentId): int {
            $cb = $this->callbacks->lockForUpdate($callbackId) ?? throw HttpException::notFound();
            if ((int) $cb['needs_review'] !== 1 || $cb['receipt'] === null || $cb['amount'] === null) {
                throw new ValidationException(['_form' => 'This payment is not waiting for review.']);
            }
            if ($this->payments->mpesaReceiptExists((string) $cb['receipt'])) {
                throw new ValidationException(['_form' => 'This M-Pesa code is already recorded.']);
            }
            $method = $cb['type_code'] === 'stk' ? 'mpesa_stk' : $this->c2bMethod();
            $paymentId = $this->paymentService->recordMpesa(
                $enrolmentId,
                (string) $cb['amount'],
                $method,
                'manual',
                (string) $cb['receipt'],
                (string) ($cb['transaction_at'] ?? gmdate('Y-m-d H:i:s')),
                $this->auth->id(),
            );
            $this->callbacks->update($callbackId, [
                'is_matched' => 1, 'needs_review' => 0, 'payment_id' => $paymentId,
                'reviewed_by_user_id' => $this->auth->id(), 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'review_note' => null,
            ]);
            $this->audit->record('match', 'mpesa_callback', $callbackId, ['receipt' => $cb['receipt'], 'amount' => $cb['amount'], 'enrolment_id' => $enrolmentId, 'payment_id' => $paymentId]);
            return $paymentId;
        });
    }

    public function dismiss(int $callbackId, string $reason): void
    {
        $this->auth->require('mpesa.dismiss');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::single('reason', 'Say what this money is, for example rent from a tenant (up to 255 characters).');
        }
        $this->db->transaction(function () use ($callbackId, $reason): void {
            $cb = $this->callbacks->lockForUpdate($callbackId) ?? throw HttpException::notFound();
            if ((int) $cb['needs_review'] !== 1) {
                throw new ValidationException(['_form' => 'This payment is not waiting for review.']);
            }
            $this->callbacks->update($callbackId, [
                'needs_review' => 0, 'reviewed_by_user_id' => $this->auth->id(), 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'review_note' => $reason,
            ]);
            $this->audit->record('dismiss', 'mpesa_callback', $callbackId, ['receipt' => $cb['receipt'], 'amount' => $cb['amount'], 'reason' => $reason]);
        });
    }

    /**
     * Takes M-Pesa money off the enrolment it was matched to and puts it back on
     * the review list. The payment is kept as reversed, without its M-Pesa code,
     * so the same code can be matched again.
     */
    public function unmatch(int $paymentId, string $reason): int
    {
        $payment = $this->paymentService->find($paymentId, 'mpesa.unmatch');
        $reason = trim($reason);
        if ($reason === '' || mb_strlen($reason) > 255) {
            throw ValidationException::single('reason', 'Say why this was the wrong learner (up to 255 characters).');
        }
        $callback = $this->callbacks->findByPayment($paymentId) ?? throw new ValidationException(['_form' => 'Only payments that came in through M-Pesa can be unmatched.']);
        $this->db->transaction(function () use ($paymentId, $payment, $callback, $reason): void {
            $locked = $this->payments->lockForUpdate($paymentId) ?? throw HttpException::notFound();
            if ((int) $locked['payment_status_id'] !== $this->lookups->idFor('payment_statuses', 'recorded')) {
                throw new ValidationException(['_form' => 'Only a recorded payment can be unmatched.']);
            }
            if ((int) Money::toCents($this->refunds->totalForPayment($paymentId)) > 0) {
                throw new ValidationException(['_form' => 'Part of this payment was refunded, so it can no longer be unmatched.']);
            }
            $this->enrolments->lockForUpdate((int) $locked['enrolment_id']);
            $this->callbacks->lockForUpdate((int) $callback['id']);
            $this->payments->update($paymentId, [
                'payment_status_id' => $this->lookups->idFor('payment_statuses', 'reversed'),
                'mpesa_receipt' => null,
                'reversed_at' => gmdate('Y-m-d H:i:s'),
                'reversed_by_user_id' => $this->auth->id(),
                'reversal_reason' => 'Unmatched: ' . $reason,
            ]);
            $this->enrolments->adjustBalance((int) $locked['enrolment_id'], (string) $locked['amount']);
            $this->callbacks->update((int) $callback['id'], [
                'is_matched' => 0, 'needs_review' => 1, 'payment_id' => null,
                'error' => 'Unmatched by staff: ' . mb_substr($reason, 0, 200),
                'reviewed_by_user_id' => $this->auth->id(), 'reviewed_at' => gmdate('Y-m-d H:i:s'), 'review_note' => $reason,
            ]);
            $this->audit->record('unmatch', 'payment', $paymentId, ['receipt_no' => $payment['receipt_no'], 'mpesa_receipt' => $callback['receipt'], 'amount' => $locked['amount'], 'reason' => $reason]);
        });
        return (int) $callback['id'];
    }

    private function c2bMethod(): string
    {
        return ($this->credentials->current()['shortcode_type_code'] ?? 'paybill') === 'till' ? 'mpesa_till' : 'mpesa_paybill';
    }
}
