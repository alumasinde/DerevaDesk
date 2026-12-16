<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BillingCallbackRepository;
use App\Repositories\InvoiceRepository;
use App\Repositories\PlatformRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\SignupRepository;
use App\Services\AuthService;
use App\Services\HealthService;
use App\Services\PlatformService;
use App\Support\LocalTime;

/** The platform portal's own pages: overview, health, maintenance, the platform audit log and the password page. */
final class PlatformController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly SchoolRepository $schools,
        private readonly InvoiceRepository $invoices,
        private readonly BillingCallbackRepository $callbacks,
        private readonly PlatformRepository $platform,
        private readonly PlatformService $service,
        private readonly HealthService $health,
        private readonly AuthService $authService,
        private readonly LocalTime $time,
        private readonly SignupRepository $signups,
    ) {
    }

    public function overview(Request $request): Response
    {
        $today = $this->time->today();
        [$from, $to] = $this->time->dayRangeUtc($this->time->monthStart(), $today);
        return $this->page->render('platform/overview.twig', [
            'counts' => $this->schools->countByStatusAcrossSchools(),
            'trials' => $this->auth->can('platform.schools.view') ? $this->schools->trialsEndingAcrossSchools($today, LocalTime::addDays($today, 7)) : [],
            'invoiceSummary' => $this->invoices->summaryAcrossSchools($today),
            'collected' => $this->invoices->collectedAcrossSchools($from, $to),
            'toReview' => $this->callbacks->countNeedsReviewAcrossSchools(),
            'signups' => $this->signups->countsSince(gmdate('Y-m-d H:i:s', time() - 7 * 86400)),
            'components' => $this->health->components(),
            'maintenance' => $this->service->maintenanceOn(),
            'nav' => 'overview',
        ]);
    }

    public function health(Request $request): Response
    {
        return $this->page->render('platform/health.twig', [
            'components' => $this->health->components(),
            'jobs' => $this->health->jobs(),
            'numbers' => $this->health->numbers(),
            'stuckMinutes' => HealthService::STUCK_MINUTES,
            'maintenance' => $this->service->maintenanceOn(),
            'nav' => 'health',
        ]);
    }

    public function maintenance(Request $request): Response
    {
        $on = $request->string('on') === '1';
        $this->service->setMaintenance($on);
        return $this->page->redirect($request, 'platform.health', [], $on
            ? 'Maintenance mode is on. Schools and learners see the maintenance page.'
            : 'Maintenance mode is off. Schools are back in.');
    }

    public function audit(Request $request): Response
    {
        return $this->page->render('platform/audit.twig', ['entries' => $this->platform->audit($request->int('page', 1)), 'nav' => 'audit']);
    }

    public function endSupport(Request $request): Response
    {
        $schoolId = $this->service->endSupportView();
        if ($schoolId === null) {
            return $this->page->redirect($request, 'platform.overview');
        }
        return $this->page->redirect($request, 'platform.schools.show', ['id' => $schoolId], 'Support view closed.');
    }

    public function editPassword(Request $request): Response
    {
        return $this->page->render('platform/password.twig');
    }

    public function updatePassword(Request $request): Response
    {
        try {
            $this->authService->changePassword(
                (array) $this->auth->user(),
                (string) $request->input('current_password', ''),
                (string) $request->input('password', ''),
                (string) $request->input('password_confirmation', ''),
            );
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/password.twig', [], $e);
        }
        return $this->page->redirect($request, 'platform.overview', [], 'Your password is changed.');
    }
}
