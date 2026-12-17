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

    /** Staff sending the prompt to any phone they type. @param array<string, mixed> $input */
    public function push(int $enrolmentId, array $input): int
    {
        $enrolment = $this->enrolment($enrolmentId);
        $v = new Validator($input);
        $phone = $v->phone('phone');
        $amount = $this->amount($v, $enrolment);
        $v->throwIfFailed();
        return $this->send($enrolment, (string) Phone::normalise((string) $phone), (int) $amount, $this->auth->id());
    }

    /**
     * A learner paying from their own link: always to the phone on file, up to the
     * balance. The caller has already checked the link and that the enrolment is theirs.
     *
     * @param array<string, mixed> $enrolment
     * @param array<string, mixed> $input amount
     */
    public function pushForLearner(array $enrolment, string $phone, array $input): int
    {
        $v = new Validator($input);
        $amount = $this->amount($v, $enrolment);
        $v->throwIfFailed();
        return $this->send($enrolment, $phone, (int) $amount, null, ['by' => 'learner_link']);
    }

    /**
     * The deposit prompt on the public school page. The request points at the
     * application, not an enrolment; the matcher marks the application paid.
     *
     * @param array<string, mixed> $application id, branch_id, application_number, phone
     */
    public function pushForApplication(array $application): int
    {
        $deposit = (int) Money::toCents((string) ($application['deposit_amount'] ?? '0'));
        if ($deposit <= 0 || $deposit % 100 !== 0) {
            throw new ValidationException(['_form' => 'This course has no deposit set for online applications.']);
        }
        return $this->sendRequest(
            [
                'branch_id' => (int) $application['branch_id'],
                'online_application_id' => (int) $application['id'],
                'phone' => (string) $application['phone'],
                'amount' => (string) $application['deposit_amount'],
                'account_ref' => (string) $application['application_number'],
                'requested_by_user_id' => null,
            ],
            (string) $application['phone'],
            $deposit,
            (string) $application['application_number'],
            'Course deposit',
            ['application_id' => (int) $application['id'], 'by' => 'public_page'],
        );
    }

    /** @param array<string, mixed> $enrolment */
    private function amount(Validator $v, array $enrolment): ?int
    {
        $amount = $v->money('amount', 'an amount', true, 100, 15_000_000);
        if ($amount !== null && $amount % 100 !== 0) {
            $v->error('amount', 'M-Pesa takes whole shillings only.');
        }
        $balance = (int) Money::toCents($enrolment['balance']);
        if ($amount !== null && $amount > max($balance, 0)) {
            $v->error('amount', $balance <= 0 ? 'This enrolment is fully paid.' : 'That is more than the balance of ' . Money::format($enrolment['balance']) . '.');
        }
        return $amount;
    }

    /**
     * @param array<string, mixed> $enrolment
     * @param array<string, mixed> $auditExtra
     */
    private function send(array $enrolment, string $phone, int $amount, ?int $userId, array $auditExtra = []): int
    {
        $enrolmentId = (int) $enrolment['id'];
        $values = [
            'branch_id' => (int) $enrolment['branch_id'],
            'enrolment_id' => $enrolmentId,
            'phone' => $phone,
            'amount' => Money::toDecimal($amount),
            'account_ref' => (string) $enrolment['learner_no'],
            'requested_by_user_id' => $userId,
        ];
        return $this->sendRequest($values, $phone, $amount, (string) $enrolment['learner_no'], 'Course fees', ['enrolment_id' => $enrolmentId] + $auditExtra, 'enrolment', $enrolmentId);
    }

    /**
     * Writes the request row, calls Daraja and audits the send, for an enrolment
     * fee or an application deposit.
     *
     * @param array<string, mixed> $values the mpesa_stk_requests row without the status
     * @param array<string, mixed> $auditExtra
     */
    private function sendRequest(array $values, string $phone, int $amount, string $accountRef, string $description, array $auditExtra, string $subjectType = 'enrolment', ?int $subjectId = null): int
    {
        $credentials = $this->settings->credentials()
            ?? throw new ValidationException(['_form' => 'M-Pesa is not set up for this school yet. Add the Daraja credentials in M-Pesa settings.']);
        $urls = $this->settings->callbackUrls() ?? throw new ValidationException(['_form' => 'M-Pesa is not set up for this school yet.']);
        try {
            $response = $this->daraja->stkPush($credentials, $phone, intdiv($amount, 100), $accountRef, $description, $urls['stk']);
        } catch (DarajaException $e) {
            $id = $this->requests->create($values + [
                'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'failed'),
                'result_desc' => mb_substr($e->getMessage(), 0, 255),
                'completed_at' => gmdate('Y-m-d H:i:s'),
            ]);
            $this->audit->record('stk_push', $subjectType, $subjectId ?? (int) ($values['enrolment_id'] ?? 0), ['stk_request_id' => $id, 'amount' => $values['amount'], 'ok' => false] + $auditExtra);
            throw new ValidationException(['_form' => $e->getMessage()]);
        }
        $id = $this->requests->create($values + [
            'mpesa_stk_status_id' => $this->lookups->idFor('mpesa_stk_statuses', 'pending'),
            'merchant_request_id' => mb_substr($response['merchant_request_id'], 0, 64),
            'checkout_request_id' => mb_substr($response['checkout_request_id'], 0, 64),
        ]);
        $this->audit->record('stk_push', $subjectType, $subjectId ?? (int) ($values['enrolment_id'] ?? 0), ['stk_request_id' => $id, 'amount' => $values['amount'], 'phone' => $phone, 'ok' => true] + $auditExtra);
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
