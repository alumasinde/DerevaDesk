<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Repositories\ApplicationRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\MpesaCredentialRepository;
use App\Repositories\MpesaStkRepository;
use App\Repositories\PaymentRepository;
use App\Support\Money;
use App\Support\Phone;

/**
 * Places M-Pesa money on enrolments. Runs inside one school (the job sets the
 * tenant). Idempotent on the M-Pesa receipt: a callback whose receipt is
 * already recorded, or was taken by an earlier callback, is marked duplicate.
 *
 * STK results go to the enrolment the push was sent from. Paybill/Till money is
 * matched by the account number the payer typed (the learner number), then by
 * phone when exactly one learner has it; anything else waits for review.
 */
final class MpesaMatcher
{
    public function __construct(
        private readonly Database $db,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly MpesaStkRepository $stk,
        private readonly MpesaCredentialRepository $credentials,
        private readonly LearnerRepository $learners,
        private readonly EnrolmentRepository $enrolments,
        private readonly LookupRepository $lookups,
        private readonly PaymentService $payments,
        private readonly SettingsService $settings,
        private readonly PaymentRepository $paymentRepo,
        private readonly ApplicationRepository $applications,
        private readonly SmsService $sms,
    ) {
    }

    /** @return string what happened: matched, review, duplicate, failed, ignored */
    public function process(int $callbackId): string
    {
        return $this->db->transaction(function () use ($callbackId): string {
            $cb = $this->callbacks->lockForUpdate($callbackId);
            if ($cb === null || $cb['processed_at'] !== null) {
                return 'ignored';
            }
            $this->callbacks->update($callbackId, ['attempts' => (int) $cb['attempts'] + 1]);
            return $cb['type_code'] === 'stk' ? $this->stkResult($cb) : $this->c2b($cb);
        });
    }

    /** Records a processing error so the job tries again later (up to its attempt limit). */
    public function failed(int $callbackId, string $error): void
    {
        $cb = $this->callbacks->find($callbackId);
        $this->callbacks->update($callbackId, ['error' => mb_substr($error, 0, 255), 'attempts' => (int) ($cb['attempts'] ?? 0) + 1]);
    }

    /** @param array<string, mixed> $cb */
    private function stkResult(array $cb): string
    {
        $payload = json_decode((string) $cb['payload'], true);
        $resultCode = (string) ($payload['Body']['stkCallback']['ResultCode'] ?? '');
        $resultDesc = mb_substr((string) ($payload['Body']['stkCallback']['ResultDesc'] ?? ''), 0, 255);
        $request = $cb['checkout_request_id'] === null ? null : $this->stk->lockByCheckoutId((string) $cb['checkout_request_id']);

        if ($resultCode !== '0') {
            if ($request !== null && $request['status_code'] === 'pending') {
                $this->stk->update((int) $request['id'], [
                    'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
                    'result_code' => mb_substr($resultCode, 0, 10),
                    'result_desc' => $resultDesc,
                    'mpesa_callback_id' => (int) $cb['id'],
                    'completed_at' => gmdate('Y-m-d H:i:s'),
                ]);
            }
            $this->done($cb, ['error' => null]);
            return 'failed';
        }
        if ($cb['receipt'] === null || $cb['amount'] === null) {
            return $this->review($cb, 'The STK result has no M-Pesa code or amount.');
        }
        if ($this->isDuplicate($cb)) {
            return 'duplicate';
        }
        if ($request === null) {
            return $this->review($cb, 'No STK request here matches this payment.');
        }
        // One STK request pays once, for the amount we asked for. A second success for
        // the same request, or a different amount, is never credited on its own.
        if ($request['payment_id'] !== null || $request['status_code'] === 'paid') {
            return $this->review($cb, 'This STK request was already paid; a second result came for it.');
        }
        if (Money::toCents((string) $cb['amount']) !== Money::toCents((string) $request['amount'])) {
            return $this->review($cb, 'The amount paid does not match the amount asked for.');
        }
        // An application deposit: mark the application paid instead of posting a
        // payment. The deposit becomes the enrolment's first payment at admit.
        if ($request['enrolment_id'] === null && $request['online_application_id'] !== null) {
            return $this->applicationResult($cb, $request, $resultDesc);
        }
        $paymentId = $this->payments->recordMpesa(
            (int) $request['enrolment_id'],
            (string) $cb['amount'],
            'mpesa_stk',
            'stk',
            (string) $cb['receipt'],
            (string) ($cb['transaction_at'] ?? gmdate('Y-m-d H:i:s')),
            null,
        );
        $this->stk->update((int) $request['id'], [
            'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'paid'),
            'result_code' => '0',
            'result_desc' => $resultDesc,
            'mpesa_callback_id' => (int) $cb['id'],
            'payment_id' => $paymentId,
            'completed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->done($cb, ['is_matched' => 1, 'needs_review' => 0, 'payment_id' => $paymentId, 'error' => null]);
        return 'matched';
    }

    /**
     * A paid STK push for an online application: move it to paid and text the
     * applicant their number. No payment row yet; admit posts the deposit.
     *
     * @param array<string, mixed> $cb
     * @param array<string, mixed> $request
     */
    private function applicationResult(array $cb, array $request, string $resultDesc): string
    {
        $applicationId = (int) $request['online_application_id'];
        $paidId = $this->lookups->idFor('online_application_statuses', 'paid');
        $app = $this->db->one(
            'SELECT a.*, s.code AS status_code FROM online_applications a JOIN online_application_statuses s ON s.id = a.online_application_status_id
              WHERE a.id = ? AND a.school_id = ? AND a.deleted_at IS NULL',
            [$applicationId, (int) $request['school_id']],
        );
        if ($app === null || !in_array($app['status_code'], ['awaiting_deposit', 'paid'], true)) {
            return $this->review($cb, 'The application this deposit was for is no longer open.');
        }
        $this->applications->updateAcrossSchools($applicationId, [
            'online_application_status_id' => $paidId,
            'paid_at' => gmdate('Y-m-d H:i:s'),
            'paid_amount' => (string) $cb['amount'],
            'paid_mpesa_receipt' => (string) $cb['receipt'],
        ]);
        $this->stk->update((int) $request['id'], [
            'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'paid'),
            'result_code' => '0',
            'result_desc' => $resultDesc,
            'mpesa_callback_id' => (int) $cb['id'],
            'completed_at' => gmdate('Y-m-d H:i:s'),
        ]);
        $this->sms->queue('other', (string) $app['phone'], sprintf(
            '%s: Hi %s, your deposit for %s is confirmed (%s). The school will contact you about starting. Keep your application number to check your status.',
            $this->sms->schoolName(),
            (string) $app['first_name'],
            (string) $app['application_number'],
            (string) $cb['receipt'],
        ), 'online_application', $applicationId, null, (int) $app['branch_id']);
        $this->done($cb, ['is_matched' => 1, 'needs_review' => 0, 'error' => null]);
        return 'matched';
    }

    /** @param array<string, mixed> $cb */
    private function c2b(array $cb): string
    {
        if ($cb['receipt'] === null || $cb['amount'] === null) {
            return $this->review($cb, 'The payment has no M-Pesa code or amount.');
        }
        if ($this->isDuplicate($cb)) {
            return 'duplicate';
        }
        $credentials = $this->credentials->current();
        if ($credentials !== null && $cb['shortcode'] === null) {
            return $this->review($cb, 'The payment does not say which M-Pesa number it was paid to.');
        }
        if ($credentials !== null
            && !in_array((string) $cb['shortcode'], array_filter([(string) $credentials['shortcode'], (string) $credentials['till_number']]), true)) {
            return $this->review($cb, 'Paid to ' . $cb['shortcode'] . ', not this school\'s number.');
        }
        $method = ($credentials['shortcode_type_code'] ?? 'paybill') === 'till' ? 'mpesa_till' : 'mpesa_paybill';

        $match = 'account_number';
        $learnerId = $this->learnerFromAccount((string) ($cb['account_ref'] ?? ''));
        if ($learnerId === null) {
            $phone = Phone::normalise((string) ($cb['phone'] ?? ''));
            $ids = $phone === null ? [] : $this->learners->idsByPhone($phone);
            if (count($ids) === 1) {
                $learnerId = $ids[0];
                $match = 'phone';
            }
        }
        if ($learnerId === null) {
            return $this->review($cb, 'No learner has this account number or phone.');
        }
        $enrolmentId = $this->pickEnrolment($learnerId);
        if ($enrolmentId === null) {
            return $this->review($cb, 'The learner has no enrolment this can go to.');
        }
        $paymentId = $this->payments->recordMpesa(
            $enrolmentId,
            (string) $cb['amount'],
            $method,
            $match,
            (string) $cb['receipt'],
            (string) ($cb['transaction_at'] ?? gmdate('Y-m-d H:i:s')),
            null,
        );
        $this->done($cb, ['is_matched' => 1, 'needs_review' => 0, 'payment_id' => $paymentId, 'error' => null]);
        return 'matched';
    }

    /** "l42", " L00042 " and "00042" all find learner L00042 of a school whose prefix is L. */
    private function learnerFromAccount(string $account): ?int
    {
        $account = strtoupper(preg_replace('/[\s\-]+/', '', $account) ?? '');
        if ($account === '') {
            return null;
        }
        $id = $this->learners->idByLearnerNo($account);
        if ($id !== null) {
            return $id;
        }
        $prefix = strtoupper($this->settings->all()['learner_no_prefix']);
        if (preg_match('/^(' . preg_quote($prefix, '/') . ')?0*(\d{1,7})$/', $account, $m) === 1) {
            return $this->learners->idByLearnerNo($prefix . str_pad($m[2], 5, '0', STR_PAD_LEFT));
        }
        return null;
    }

    /**
     * The enrolment the money belongs to: the oldest active (or on hold) one that
     * still owes; else the only active one, as a credit. Anything else is for review.
     */
    private function pickEnrolment(int $learnerId): ?int
    {
        $open = array_values(array_filter($this->enrolments->forMatching($learnerId), static fn (array $e): bool => in_array($e['status_code'], ['active', 'on_hold'], true)));
        foreach ($open as $enrolment) {
            if ((float) $enrolment['balance'] > 0) {
                return (int) $enrolment['id'];
            }
        }
        $active = array_values(array_filter($open, static fn (array $e): bool => $e['status_code'] === 'active'));
        return count($active) === 1 ? (int) $active[0]['id'] : null;
    }

    /** @param array<string, mixed> $cb */
    private function isDuplicate(array $cb): bool
    {
        $receipt = (string) $cb['receipt'];
        $recorded = $this->paymentRepo->mpesaReceiptExists($receipt);
        if (!$recorded && !$this->callbacks->receiptSeenBefore($receipt, (int) $cb['id'])) {
            return false;
        }
        $this->done($cb, ['is_duplicate' => 1, 'needs_review' => 0, 'error' => null]);
        return true;
    }

    /** @param array<string, mixed> $cb */
    private function review(array $cb, string $reason): string
    {
        $this->done($cb, ['needs_review' => 1, 'error' => mb_substr($reason, 0, 255)]);
        return 'review';
    }

    /** @param array<string, mixed> $cb @param array<string, mixed> $values */
    private function done(array $cb, array $values): void
    {
        $this->callbacks->update((int) $cb['id'], $values + ['processed_at' => gmdate('Y-m-d H:i:s')]);
    }
}
