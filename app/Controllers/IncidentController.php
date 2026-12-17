<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\IncidentRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Services\IncidentService;
use App\Support\PersonName;

/** The incident log: list, report form, and the NTSA-reported flag. */
final class IncidentController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly IncidentRepository $incidents,
        private readonly BranchRepository $branches,
        private readonly VehicleRepository $vehicles,
        private readonly InstructorRepository $instructors,
        private readonly LearnerRepository $learners,
        private readonly LookupRepository $lookups,
        private readonly IncidentService $service,
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->auth->branchScope('incidents.view');
        $branch = $request->string('branch');
        return $this->page->render('incidents/index.twig', [
            'page' => $this->incidents->list($scope, ctype_digit($branch) ? (int) $branch : null, $request->int('page', 1)),
            'branchOptions' => $this->branches->options($scope),
            'nav' => 'compliance',
        ], ['results' => 'incidents/_table.twig']);
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        $scope = $this->auth->branchScope('incidents.report');
        $instructors = array_map(static fn (array $i): array => [
            'value' => (int) $i['id'],
            'label' => PersonName::fromRow($i),
        ], $this->instructors->forBranches($scope, true));
        $vehicles = array_map(static fn (array $v): array => [
            'value' => (int) $v['id'],
            'label' => $v['plate'] . ($v['make_model'] ? ' · ' . $v['make_model'] : ''),
        ], $this->vehicles->forBranches($scope, true));
        return [
            'branchOptions' => $this->branches->options($scope),
            'severityOptions' => $this->lookups->options('incident_severities'),
            'vehicleOptions' => $vehicles,
            'instructorOptions' => $instructors,
            'nav' => 'compliance',
        ];
    }

    public function create(Request $request): Response
    {
        return $this->page->render('incidents/form.twig', $this->formData());
    }

    public function store(Request $request): Response
    {
        try {
            $id = $this->service->record($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'incidents/form.twig', $this->formData(), $e);
        }
        return $this->page->redirect($request, 'incidents.index', [], 'Incident logged.');
    }

    public function markReported(Request $request): Response
    {
        try {
            $this->service->markReported($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'incidents.index', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'incidents.index', [], 'Marked as reported to NTSA.');
    }
}
