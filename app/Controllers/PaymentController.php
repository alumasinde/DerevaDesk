<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\MpesaCallbackRepository;
use App\Repositories\PaymentRepository;
use App\Repositories\RefundRepository;
use App\Repositories\SmsLogRepository;
use App\Services\ExportService;
use App\Services\PaymentService;
use App\Services\ReportService;
use App\Services\SettingsService;
use App\Services\SmsService;
use App\Support\LocalTime;
use App\Support\Validator;

final class PaymentController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly PaymentRepository $payments,
        private readonly EnrolmentRepository $enrolments,
        private readonly BranchRepository $branches,
        private readonly PaymentService $service,
        private readonly SettingsService $settings,
        private readonly LocalTime $time,
        private readonly RefundRepository $refunds,
        private readonly MpesaCallbackRepository $callbacks,
        private readonly SmsLogRepository $smsLog,
        private readonly SmsService $sms,
        private readonly ExportService $exports,
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->auth->branchScope('payments.view');
        return $this->page->render('payments/index.twig', [
            'page' => $this->payments->list($scope, $this->filters($request), $request->int('page', 1)),
            'methodOptions' => $this->service->methodOptions(),
            'branchOptions' => $this->branches->options($scope),
            'nav' => 'payments',
        ], ['results' => 'payments/_table.twig']);
    }

    /** Payments matching the list filters, as a CSV file. Needs payments.view and payments.export. */
    public function export(Request $request): Response
    {
        $this->auth->require('payments.view');
        $scope = ReportService::intersect($this->auth->branchScope('payments.view'), $this->auth->branchScope('payments.export'));
        return $this->exports->payments($scope, $this->filters($request));
    }

    /** @return array<string, mixed> */
    private function filters(Request $request): array
    {
        $v = new Validator($request->query);
        $from = $v->date('from', 'from', false);
        $to = $v->date('to', 'to', false);
        $method = $request->string('method');
        $branch = $request->string('branch');
        return [
            'q' => $request->string('q'),
            'method' => ctype_digit($method) ? (int) $method : null,
            'branch' => ctype_digit($branch) ? (int) $branch : null,
            'from' => $from === null ? null : $this->time->dayRangeUtc($from, $from)[0],
            'to' => $to === null ? null : $this->time->dayRangeUtc($to, $to)[1],
        ];
    }

    /** @return array<string, mixed> */
    private function formData(array $enrolment): array
    {
        return [
            'enrolment' => $enrolment,
            'methodOptions' => $this->service->methodOptions(),
            'feeTypeOptions' => $this->service->feeTypeOptions(),
            'now' => $this->time->nowLocalInput(),
            'nav' => 'payments',
        ];
    }

    /** @return array<string, mixed> */
    private function enrolment(int $id): array
    {
        $enrolment = $this->enrolments->find($id);
        if ($enrolment === null || !$this->auth->canInBranch('learners.view', (int) $enrolment['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch('payments.record', (int) $enrolment['branch_id']);
        return $enrolment;
    }

    public function create(Request $request): Response
    {
        return $this->page->render('payments/form.twig', $this->formData($this->enrolment($request->routeInt('enrolmentId'))));
    }

    public function store(Request $request): Response
    {
        $enrolmentId = $request->routeInt('enrolmentId');
        try {
            $id = $this->service->record($enrolmentId, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'payments/form.twig', $this->formData($this->enrolment($enrolmentId)), $e);
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $id], 'Payment recorded.');
    }

    public function show(Request $request): Response
    {
        return $this->page->render('payments/show.twig', $this->showData($this->service->find($request->routeInt('id'))));
    }

    /** @param array<string, mixed> $payment @return array<string, mixed> */
    private function showData(array $payment): array
    {
        $refunds = $this->refunds->forPayment((int) $payment['id']);
        $refunded = array_sum(array_map(static fn (array $r): int => (int) \App\Support\Money::toCents($r['amount']), $refunds));
        return [
            'payment' => $payment,
            'settings' => $this->settings->all(),
            'refunds' => $refunds,
            'refundable' => \App\Support\Money::toDecimal(max(0, (int) \App\Support\Money::toCents($payment['amount']) - $refunded)),
            'refundMethodOptions' => $this->service->refundMethodOptions(),
            'callback' => $this->callbacks->findByPayment((int) $payment['id']),
            'smsLog' => $this->smsLog->forSubject('payment', (int) $payment['id']),
            'now' => $this->time->nowLocalInput(),
            'nav' => 'payments',
        ];
    }

    public function refund(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->refund($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'payments/show.twig', $this->showData($this->service->find($id)), $e);
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $id], 'Refund recorded. The balance went up.');
    }

    public function resendReceipt(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->sms->resendReceipt($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'payments.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $id], 'Receipt SMS queued.');
    }

    public function reverse(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->reverse($id, $request->string('reason'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'payments.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $id], 'Payment reversed. The balance went back up.');
    }

    public function updateReference(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->updateReference($id, $request->string('reference'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'payments.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'payments.show', ['id' => $id], 'Reference saved.');
    }
}
