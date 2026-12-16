<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Mpesa\DarajaClient;
use App\Mpesa\DarajaException;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LookupRepository;
use App\Repositories\MpesaStkRepository;
use App\Support\Money;
use App\Support\Phone;
use App\Support\Validator;

/** Sends the M-Pesa PIN prompt to a payer's phone for an enrolment's fees. */
final class StkPushService
{
    public function __construct(
        private readonly EnrolmentRepository $enrolments,
        private readonly MpesaStkRepository $requests,
        private readonly LookupRepository $lookups,
        private readonly MpesaSettingsService $settings,
        private readonly DarajaClient $daraja,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> the enrolment, checked for access */
    public function enrolment(int $enrolmentId): array
    {
        $enrolment = $this->enrolments->find($enrolmentId);
        if ($enrolment === null || !$this->auth->canInBranch('learners.view', (int) $enrolment['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch('mpesa.stk_push', (int) $enrolment['branch_id']);
        return $enrolment;
    }

    public function isConfigured(): bool
    {
        return $this->settings->credentials() !== null;
    }

    /** @param array<string, mixed> $input */
    public function push(int $enrolmentId, array $input): int
    {
        $enrolment = $this->enrolment($enrolmentId);
        $credentials = $this->settings->credentials()
            ?? throw new ValidationException(['_form' => 'M-Pesa is not set up for this school yet. Add the Daraja credentials in M-Pesa settings.']);
        $urls = $this->settings->callbackUrls() ?? throw new ValidationException(['_form' => 'M-Pesa is not set up for this school yet.']);

        $v = new Validator($input);
        $phone = $v->phone('phone');
        $amount = $v->money('amount', 'an amount', true, 100, 15_000_000);
        if ($amount !== null && $amount % 100 !== 0) {
            $v->error('amount', 'M-Pesa takes whole shillings only.');
        }
        $balance = (int) Money::toCents($enrolment['balance']);
        if ($amount !== null && $amount > max($balance, 0)) {
            $v->error('amount', $balance <= 0 ? 'This enrolment is fully paid.' : 'That is more than the balance of ' . Money::format($enrolment['balance']) . '.');
        }
        $v->throwIfFailed();
        $phone = (string) Phone::normalise((string) $phone);

        $values = [
            'branch_id' => (int) $enrolment['branch_id'],
            'enrolment_id' => $enrolmentId,
            'phone' => $phone,
            'amount' => Money::toDecimal((int) $amount),
            'account_ref' => (string) $enrolment['learner_no'],
            'requested_by_user_id' => $this->auth->id(),
        ];
        try {
            $response = $this->daraja->stkPush($credentials, $phone, intdiv((int) $amount, 100), (string) $enrolment['learner_no'], 'Course fees', $urls['stk']);
        } catch (DarajaException $e) {
            $id = $this->requests->create($values + [
                'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
                'result_desc' => mb_substr($e->getMessage(), 0, 255),
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->audit->record('stk_push', 'enrolment', $enrolmentId, ['stk_request_id' => $id, 'amount' => $values['amount'], 'ok' => false]);
            throw new ValidationException(['_form' => $e->getMessage()]);
        }
        $id = $this->requests->create($values + [
            'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'pending'),
            'merchant_request_id' => mb_substr($response['merchant_request_id'], 0, 64),
            'checkout_request_id' => mb_substr($response['checkout_request_id'], 0, 64),
        ]);
        $this->audit->record('stk_push', 'enrolment', $enrolmentId, ['stk_request_id' => $id, 'amount' => $values['amount'], 'phone' => $phone, 'ok' => true]);
        return $id;
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $request = $this->requests->find($id) ?? throw HttpException::notFound();
        $this->enrolment((int) $request['enrolment_id']);
        return $request;
    }
}
