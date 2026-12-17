<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\ValidationException;
use App\Repositories\InvoiceRepository;
use App\Repositories\LookupRepository;
use App\Repositories\PlanRepository;
use App\Repositories\PlatformRepository;
use App\Repositories\SchoolRepository;
use App\Services\AccountClosureService;
use App\Services\BillingService;
use App\Services\PlanService;
use App\Services\PlatformService;
use App\Services\SchoolService;

/** Schools in the platform portal: the list, one school's page and what staff can do to it. */
final class PlatformSchoolController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly Router $router,
        private readonly SchoolRepository $schools,
        private readonly InvoiceRepository $invoices,
        private readonly PlanRepository $plans,
        private readonly PlatformRepository $platform,
        private readonly LookupRepository $lookups,
        private readonly PlatformService $service,
        private readonly BillingService $billing,
        private readonly PlanService $planService,
        private readonly SchoolService $schoolService,
        private readonly AccountClosureService $closures,
    ) {
    }

    public function index(Request $request): Response
    {
        $filters = ['q' => $request->string('q'), 'status' => $request->string('status'), 'plan' => $request->string('plan')];
        $statuses = array_map(static fn (array $r): array => ['value' => $r['code'], 'label' => $r['name']], $this->lookups->all('school_statuses'));
        if ($this->auth->canAny('platform.schools.delete', 'platform.schools.restore')) {
            $statuses[] = ['value' => 'deleted', 'label' => 'Deleted'];
        }
        $plans = array_map(static fn (array $p): array => ['value' => $p['code'], 'label' => $p['name']], $this->plans->all(false));
        return $this->page->render('platform/schools/index.twig', [
            'schools' => $this->schools->listAcrossSchoolsForPlatform($filters, $request->int('page', 1)),
            'statusOptions' => $statuses,
            'planOptions' => $plans,
            'nav' => 'schools',
        ], ['results' => 'platform/schools/_table.twig']);
    }

    public function create(Request $request): Response
    {
        return $this->page->render('platform/schools/create.twig', $this->createData());
    }

    public function store(Request $request): Response
    {
        try {
            $created = $this->service->createSchool($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/schools/create.twig', $this->createData(), $e);
        }
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $created['school_id']], 'School opened on a free trial. Give the owner their temporary password; they choose their own when they first log in.');
    }

    public function confirmDelete(Request $request): Response
    {
        return $this->page->render('platform/schools/delete.twig', $this->deleteData($request->routeInt('id')));
    }

    public function delete(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->deleteSchool($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/schools/delete.twig', $this->deleteData($id), $e);
        }
        return $this->page->redirect($request, 'platform.schools', ['status' => 'deleted'], 'School deleted. Its people can no longer sign in. You can bring it back from this list.');
    }

    public function restore(Request $request): Response
    {
        $name = $this->service->restoreSchool($request->routeInt('id'));
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $request->routeInt('id')], $name . ' is back, suspended. Reopen it when ready.');
    }

    public function show(Request $request): Response
    {
        return $this->page->render('platform/schools/show.twig', $this->data($request->routeInt('id')));
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('platform/schools/edit.twig', ['account' => $this->service->school($request->routeInt('id')), 'nav' => 'schools']);
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->updateSchool($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/schools/edit.twig', ['account' => $this->service->school($id), 'nav' => 'schools'], $e);
        }
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $id], 'School details saved.');
    }

    public function extendTrial(Request $request): Response
    {
        return $this->act($request, fn (int $id): string => 'Trial now ends on ' . date('j M Y', (int) strtotime($this->service->extendTrial($id, $request->body))) . '.');
    }

    public function publicPage(Request $request): Response
    {
        $enabled = ($request->body['enabled'] ?? '') === '1';
        return $this->act($request, function (int $id) use ($enabled): string {
            $this->service->setPublicPage($id, $enabled);
            return $enabled ? 'Public page enabled by the platform. The school still controls whether it is published.' : 'Public page switched off by the platform. Every public address now shows the unavailable notice.';
        });
    }

    public function changePlan(Request $request): Response
    {
        return $this->act($request, fn (int $id): string => 'Moved to the ' . $this->planService->changeForSchool($id, $request->string('plan'))['name'] . ' plan.');
    }

    public function suspend(Request $request): Response
    {
        return $this->act($request, function (int $id) use ($request): string {
            $this->service->suspend($id, $request->string('suspend_reason'));
            return 'School suspended. Its staff now see only the Subscription page.';
        });
    }

    public function reactivate(Request $request): Response
    {
        return $this->act($request, function (int $id) use ($request): string {
            $this->service->reactivate($id, $request->string('why'));
            return 'School reopened.';
        });
    }

    /** Reopens an account its owner closed, while its data is still kept. It comes back suspended. */
    public function reopenClosed(Request $request): Response
    {
        return $this->act($request, function (int $id) use ($request): string {
            $this->closures->reopen($id, $request->string('why'));
            return 'Account reopened as suspended. Reactivate it when ready.';
        });
    }

    public function issueInvoice(Request $request): Response
    {
        return $this->act($request, fn (int $id): string => 'Invoice ' . $this->billing->invoiceNumber($this->billing->issueNow($id)) . ' issued and sent to the owner by SMS.');
    }

    public function adjustCredit(Request $request): Response
    {
        return $this->act($request, function (int $id) use ($request): string {
            $this->billing->adjustCredit($id, $request->body);
            return 'SMS credit changed.';
        });
    }

    public function addNote(Request $request): Response
    {
        return $this->act($request, function (int $id) use ($request): string {
            $this->service->addNote($id, $request->string('body'));
            return 'Note added.';
        });
    }

    public function deleteNote(Request $request): Response
    {
        $schoolId = $this->service->deleteNote($request->routeInt('id'));
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $schoolId], 'Note deleted.');
    }

    /** Opens the school read-only, as its staff see it. */
    public function support(Request $request): Response
    {
        $slug = $this->service->startSupportView($request->routeInt('id'));
        return Response::hardRedirect($this->router->url('school.dashboard', ['school' => $slug]), $request);
    }

    /** @return array<string, mixed> */
    private function createData(): array
    {
        return [
            'planOptions' => array_map(static fn (array $p): array => ['value' => $p['code'], 'label' => $p['name']], $this->plans->all()),
            'trialDays' => $this->schoolService->trialDays(),
            'nav' => 'schools',
        ];
    }

    /** @return array<string, mixed> */
    private function deleteData(int $id): array
    {
        return [
            'account' => $this->service->school($id),
            'usage' => $this->schools->usageAcrossSchools($id),
            'open' => $this->invoices->openForSchoolAcrossSchools($id),
            'nav' => 'schools',
        ];
    }

    /** Runs one action on the school, then back to its page with a toast, or the page again with the errors. */
    private function act(Request $request, callable $action): Response
    {
        $id = $request->routeInt('id');
        try {
            $message = $action($id);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/schools/show.twig', $this->data($id), $e);
        }
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $id], $message);
    }

    /** @return array<string, mixed> */
    private function data(int $id): array
    {
        $school = $this->service->school($id);
        $usage = $this->schools->usageAcrossSchools($id);
        $canBilling = $this->auth->canAny('platform.invoices.view', 'platform.sms_credit.view');
        return [
            'account' => $school,
            'publicPage' => $this->service->publicPage($id),
            'usage' => $usage,
            'owner' => $this->schools->ownerAcrossSchools($id),
            'coveredUntil' => BillingService::coveredUntil($school),
            'open' => $this->auth->can('platform.invoices.view') ? $this->invoices->openForSchoolAcrossSchools($id) : [],
            'recent' => $this->auth->can('platform.invoices.view') ? $this->invoices->listAcrossSchools(['school' => $id], 1) : null,
            'credit' => $canBilling ? $this->invoices->creditBalanceAcrossSchools($id) : '0',
            'accountCredit' => $this->auth->can('platform.invoices.view') ? $this->invoices->accountCreditBalanceAcrossSchools($id) : '0',
            'accountCreditEntries' => $this->auth->can('platform.invoices.view') ? $this->invoices->accountCreditEntriesAcrossSchools($id, 10) : [],
            'creditEntries' => $this->auth->can('platform.sms_credit.view') ? $this->invoices->creditEntriesAcrossSchools($id, 10) : [],
            'notes' => $this->auth->can('platform.support.view') ? $this->platform->notes($id) : [],
            'plans' => array_map(static fn (array $p): array => $p + ['misfit' => PlanService::misfit($p, $usage)], $this->planService->choices()),
            'today' => $this->billing->today(),
            'nav' => 'schools',
        ];
    }
}
