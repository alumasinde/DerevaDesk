<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BillingCallbackRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PlanRepository;
use App\Services\BillingPaymentService;
use App\Services\BillingService;
use App\Services\PlanService;

/** Plans, invoices and subscription payments in the platform portal. */
final class PlatformBillingController
{
    public function __construct(
        private readonly Page $page,
        private readonly PlanRepository $plans,
        private readonly InvoiceRepository $invoices,
        private readonly BillingCallbackRepository $callbacks,
        private readonly LookupRepository $lookups,
        private readonly BillingService $billing,
        private readonly BillingPaymentService $payments,
        private readonly PlanService $planService,
    ) {
    }

    public function plans(Request $request): Response
    {
        return $this->page->render('platform/plans/index.twig', ['plans' => $this->plans->all(false), 'nav' => 'plans']);
    }

    public function editPlan(Request $request): Response
    {
        return $this->page->render('platform/plans/edit.twig', ['plan' => $this->plan($request->routeInt('id')), 'nav' => 'plans']);
    }

    public function updatePlan(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->planService->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/plans/edit.twig', ['plan' => $this->plan($id), 'nav' => 'plans'], $e);
        }
        return $this->page->redirect($request, 'platform.plans', [], 'Plan saved. New invoices use it; invoices already issued keep their price.');
    }

    public function invoices(Request $request): Response
    {
        $filters = ['status' => $request->int('status', 0) ?: null, 'q' => $request->string('q')];
        return $this->page->render('platform/invoices/index.twig', [
            'invoices' => $this->invoices->listAcrossSchools($filters, $request->int('page', 1)),
            'statusOptions' => $this->lookups->options('invoice_statuses'),
            'nav' => 'invoices',
        ], ['results' => 'platform/invoices/_table.twig']);
    }

    public function invoice(Request $request): Response
    {
        return $this->page->render('platform/invoices/show.twig', $this->invoiceData($request->routeInt('id')));
    }

    public function recordPayment(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->billing->recordManualPayment($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/invoices/show.twig', $this->invoiceData($id), $e);
        }
        return $this->page->redirect($request, 'platform.invoices.show', ['id' => $id], 'Payment recorded.');
    }

    public function void(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->billing->void($id, $request->string('reason'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/invoices/show.twig', $this->invoiceData($id), $e);
        }
        return $this->page->redirect($request, 'platform.invoices.show', ['id' => $id], 'Invoice voided. The billing job bills that month again.');
    }

    public function payments(Request $request): Response
    {
        $all = $request->string('show') === 'all';
        return $this->page->render('platform/payments/index.twig', [
            'payments' => $this->callbacks->listAcrossSchools(!$all, $request->int('page', 1)),
            'showAll' => $all,
            'nav' => 'payments',
        ], ['results' => 'platform/payments/_table.twig']);
    }

    public function match(Request $request): Response
    {
        try {
            $this->payments->match($request->routeInt('id'), $request->string('invoice_no'), $request->string('note'));
        } catch (ValidationException $e) {
            return $this->paymentsAgain($request, $e);
        }
        return $this->page->redirect($request, 'platform.payments', [], 'Payment placed on the invoice.');
    }

    public function dismiss(Request $request): Response
    {
        try {
            $this->payments->dismiss($request->routeInt('id'), $request->string('note'));
        } catch (ValidationException $e) {
            return $this->paymentsAgain($request, $e);
        }
        return $this->page->redirect($request, 'platform.payments', [], 'Payment set aside.');
    }

    private function paymentsAgain(Request $request, ValidationException $e): Response
    {
        return $this->page->invalid($request, 'platform/payments/index.twig', [
            'payments' => $this->callbacks->listAcrossSchools(true, 1),
            'showAll' => false,
            'failedId' => $request->routeInt('id'),
            'nav' => 'payments',
        ], $e);
    }

    /** @return array<string, mixed> */
    private function plan(int $id): array
    {
        return $this->plans->find($id) ?? throw HttpException::notFound();
    }

    /** @return array<string, mixed> */
    private function invoiceData(int $id): array
    {
        $invoice = $this->invoices->findAcrossSchools($id) ?? throw HttpException::notFound();
        $names = array_column($this->lookups->all('payment_methods'), 'name', 'code');
        $methods = [];
        foreach (['cash', 'bank', 'mpesa_paybill', 'mpesa_till'] as $code) {
            $methods[] = ['value' => $this->lookups->idFor('payment_methods', $code), 'label' => (string) ($names[$code] ?? $code)];
        }
        return [
            'invoice' => $invoice,
            'lines' => $this->invoices->lines($id),
            'paid' => $this->invoices->payments($id),
            'balance' => $this->billing->balanceCents($invoice),
            'methodOptions' => $methods,
            'nav' => 'invoices',
        ];
    }
}
