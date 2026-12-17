<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\AlertRepository;
use App\Repositories\BranchRepository;
use App\Services\ComplianceService;
use App\Services\ExportService;

/** Compliance alerts, instructors per branch and the school licence. */
final class ComplianceController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly AlertRepository $alerts,
        private readonly BranchRepository $branches,
        private readonly ComplianceService $service,
        private readonly ExportService $exports,
    ) {
    }

    /** @return array<string, mixed> */
    private function data(Request $request): array
    {
        $scope = $this->auth->branchScope($this->auth->can('compliance.alerts_view') ? 'compliance.alerts_view' : 'compliance.view');
        $branch = $request->string('branch');
        $status = $request->string('status') === 'resolved' ? 'resolved' : '';
        return [
            'page' => $this->alerts->list($scope, $status, ctype_digit($branch) ? (int) $branch : null, $request->int('page', 1)),
            'branchOptions' => $this->branches->options($scope),
            'counts' => $this->service->instructorCounts($scope),
            'minInstructors' => $this->service->minInstructors(),
            'leadDays' => $this->service->leadDays(),
            'status' => $status,
            'nav' => 'compliance',
        ];
    }

    public function index(Request $request): Response
    {
        return $this->page->render('compliance/index.twig', $this->data($request), ['results' => 'compliance/_table.twig']);
    }

    public function check(Request $request): Response
    {
        $result = $this->service->sync();
        $message = sprintf('Checked. %d new %s, %d closed.', $result['opened'], $result['opened'] === 1 ? 'alert' : 'alerts', $result['closed']);
        return $this->page->redirect($request, 'compliance.index', [], $message);
    }

    public function resolveForm(Request $request): Response
    {
        return $this->page->render('compliance/resolve.twig', ['alert' => $this->service->find($request->routeInt('id')), 'nav' => 'compliance']);
    }

    public function resolve(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->resolve($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'compliance/resolve.twig', ['alert' => $this->service->find($id), 'nav' => 'compliance'], $e);
        }
        return $this->page->redirect($request, 'compliance.index', [], 'Alert closed.');
    }

    public function updateLicence(Request $request): Response
    {
        try {
            $this->service->updateSchoolLicence($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'compliance/index.twig', $this->data($request), $e);
        }
        return $this->page->redirect($request, 'compliance.index', [], 'School licence saved.');
    }

    public function updateRegistration(Request $request): Response
    {
        try {
            $this->service->updateSchoolRegistration($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'compliance/index.twig', $this->data($request), $e);
        }
        return $this->page->redirect($request, 'compliance.index', [], 'Registration details saved.');
    }

    public function export(Request $request): Response
    {
        return $this->page->render('compliance/export.twig', ['nav' => 'compliance']);
    }

    public function exportVehicles(Request $request): Response
    {
        return $this->exports->ntsaVehicles($this->auth->branchScope('compliance.ntsa_export'));
    }

    public function exportInstructors(Request $request): Response
    {
        return $this->exports->ntsaInstructors($this->auth->branchScope('compliance.ntsa_export'));
    }
}
