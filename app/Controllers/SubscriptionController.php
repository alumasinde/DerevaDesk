<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Mpesa\PlatformMpesa;
use App\Repositories\BillingCallbackRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\SchoolRepository;
use App\Services\AccountClosureService;
use App\Services\AuthService;
use App\Services\BillingPaymentService;
use App\Services\BillingService;
use App\Services\PlanService;

/** The school's Subscription page: plan, trial or paid-until date, invoices, paying by M-Pesa, changing plan. */
final class SubscriptionController
{
    public function __construct(
        private readonly Page $page,
        private readonly TenantContext $tenant,
        private readonly InvoiceRepository $invoices,
        private readonly SchoolRepository $schools,
        private readonly BillingCallbackRepository $callbacks,
        private readonly BillingService $billing,
        private readonly BillingPaymentService $payments,
        private readonly PlanService $plans,
        private readonly PlatformMpesa $platformMpesa,
        private readonly AccountClosureService $closures,
        private readonly AuthService $authService,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly Router $router,
    ) {
    }

    public function show(Request $request): Response
    {
        return $this->page->render('subscription/show.twig', $this->data($request));
    }

    public function invoice(Request $request): Response
    {
        return $this->page->render('subscription/invoice.twig', $this->invoiceData($request->routeInt('id')));
    }

    public function pay(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $stkId = $this->payments->push($this->schoolId(), $id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'subscription/invoice.twig', $this->invoiceData($id), $e);
        }
        return $this->page->redirect($request, 'subscription.invoice', ['id' => $id, 'sent' => $stkId], 'Payment request sent. Enter your M-Pesa PIN on the phone.');
    }

    /** Polled while the PIN prompt waits. */
    public function stkStatus(Request $request): Response
    {
        return $this->page->render('subscription/_stk_status.twig', ['stk' => $this->payments->stk($this->schoolId(), $request->routeInt('id'))]);
    }

    public function changePlan(Request $request): Response
    {
        try {
            $plan = $this->plans->changeOwn($this->schoolId(), $request->string('plan'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'subscription/show.twig', $this->data($request), $e);
        }
        return $this->page->redirect($request, 'subscription.show', [], "You're on the {$plan['name']} plan now. The next invoice uses its price.");
    }

    /** The page where the owner closes the school's account. */
    public function showClose(Request $request): Response
    {
        return $this->page->render('subscription/close.twig', $this->closeData());
    }

    /** Closes the account at once and logs the user out. */
    public function close(Request $request): Response
    {
        try {
            $this->closures->close($this->schoolId(), $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'subscription/close.twig', $this->closeData(), $e);
        }
        $this->authService->logout($this->auth->id(), $this->schoolId());
        $this->session->flash('Your school account is closed. Contact support if you change your mind.');
        return Response::hardRedirect($this->router->url('login'), $request);
    }

    /** @return array<string, mixed> */
    private function closeData(): array
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($this->schoolId()) ?? throw HttpException::notFound();
        return ['account' => $school, 'open' => $this->invoices->openOwn(), 'retentionDays' => $this->closures->retentionDays(), 'nav' => 'subscription'];
    }

    /** @return array<string, mixed> */
    private function data(Request $request): array
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($this->schoolId()) ?? throw HttpException::notFound();
        $usage = $this->schools->usageAcrossSchools($this->schoolId());
        $plans = array_map(static fn (array $p): array => $p + ['misfit' => PlanService::misfit($p, $usage)], $this->plans->choices());
        return [
            'account' => $school,
            'coveredUntil' => BillingService::coveredUntil($school),
            'open' => $this->invoices->openOwn(),
            'history' => $this->invoices->listOwn($request->int('page', 1)),
            'plans' => $plans,
            'usage' => $usage,
            'credit' => $this->invoices->creditBalanceAcrossSchools($this->schoolId()),
            'accountCredit' => $this->invoices->accountCreditBalanceAcrossSchools($this->schoolId()),
            'payTo' => $this->platformMpesa->payTo(),
            'graceDays' => $this->billing->graceDays(),
            'nav' => 'subscription',
        ];
    }

    /** @return array<string, mixed> */
    private function invoiceData(int $id): array
    {
        $invoice = $this->invoices->findOwn($id) ?? throw HttpException::notFound();
        return [
            'invoice' => $invoice,
            'lines' => $this->invoices->lines($id),
            'paid' => $this->invoices->payments($id),
            'balance' => $this->billing->balanceCents($invoice),
            'payTo' => $this->platformMpesa->payTo(),
            'stkReady' => $this->payments->isConfigured(),
            'recent' => $this->callbacks->stkForInvoice($id, $this->schoolId()),
            'nav' => 'subscription',
        ];
    }

    private function schoolId(): int
    {
        return $this->tenant->schoolId();
    }
}
