<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Services\VehicleService;
use App\Support\LocalTime;

final class VehicleController
{
    public function __construct(
        private readonly Page $page,
        private readonly Auth $auth,
        private readonly VehicleRepository $vehicles,
        private readonly BranchRepository $branches,
        private readonly LookupRepository $lookups,
        private readonly VehicleService $service,
        private readonly LocalTime $time,
    ) {
    }

    public function index(Request $request): Response
    {
        $scope = $this->auth->branchScope('vehicles.view');
        $branch = $request->string('branch');
        $status = $request->string('status');
        if ($status === 'deleted' && !$this->auth->can('vehicles.restore')) {
            $status = '';
        }
        $list = $this->vehicles->list($scope, $request->string('q'), ctype_digit($branch) ? (int) $branch : null, $status, $request->int('page', 1), $request->string('sort') ?: null, $request->string('dir') ?: null);
        return $this->page->render('vehicles/index.twig', [
            'page' => $list,
            'branchOptions' => $this->branches->options($scope),
            'nav' => 'vehicles',
        ], ['results' => 'vehicles/_table.twig']);
    }

    /** @return array<string, mixed> */
    private function formData(?array $vehicle, string $permission): array
    {
        return [
            'vehicle' => $vehicle,
            'branchOptions' => $this->branches->options($this->auth->branchScope($permission)),
            'classOptions' => $this->lookups->options('licence_classes'),
            'nav' => 'vehicles',
        ];
    }

    public function show(Request $request): Response
    {
        $vehicle = $this->service->find($request->routeInt('id'), 'vehicles.view', $this->auth->can('vehicles.restore'));
        return $this->page->render('vehicles/show.twig', [
            'vehicle' => $vehicle,
            'check' => $this->vehicles->latestCheck((int) $vehicle['id']),
            'safetyItems' => VehicleService::SAFETY_ITEMS,
            'nav' => 'vehicles',
        ]);
    }

    public function checkForm(Request $request): Response
    {
        $vehicle = $this->service->find($request->routeInt('id'), 'vehicles.update');
        return $this->page->render('vehicles/check.twig', ['vehicle' => $vehicle, 'safetyItems' => VehicleService::SAFETY_ITEMS, 'today' => $this->time->today(), 'nav' => 'vehicles']);
    }

    public function recordCheck(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->recordCheck($id, $request->body);
        } catch (ValidationException $e) {
            $vehicle = $this->service->find($id, 'vehicles.update');
            return $this->page->invalid($request, 'vehicles/check.twig', ['vehicle' => $vehicle, 'safetyItems' => VehicleService::SAFETY_ITEMS, 'today' => $this->time->today(), 'nav' => 'vehicles'], $e);
        }
        return $this->page->redirect($request, 'vehicles.show', ['id' => $id], 'Safety check saved.');
    }

    public function create(Request $request): Response
    {
        return $this->page->render('vehicles/form.twig', $this->formData(null, 'vehicles.create'));
    }

    public function store(Request $request): Response
    {
        try {
            $this->service->create($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'vehicles/form.twig', $this->formData(null, 'vehicles.create'), $e);
        }
        return $this->page->redirect($request, 'vehicles.index', [], 'Car added.');
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('vehicles/form.twig', $this->formData($this->service->find($request->routeInt('id'), 'vehicles.update'), 'vehicles.update'));
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->update($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'vehicles/form.twig', $this->formData($this->service->find($id, 'vehicles.update'), 'vehicles.update'), $e);
        }
        return $this->page->redirect($request, 'vehicles.index', [], 'Car saved.');
    }

    public function setOnRoad(Request $request): Response
    {
        $onRoad = $request->string('on_road') === '1';
        $this->service->setOnRoad($request->routeInt('id'), $onRoad);
        return $this->page->redirect($request, 'vehicles.index', [], $onRoad ? 'Car back on the road.' : 'Car taken off the road. It can no longer be booked.');
    }

    public function delete(Request $request): Response
    {
        try {
            $this->service->delete($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'vehicles.index', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'vehicles.index', [], 'Car deleted. You can restore it from deleted cars.');
    }

    public function restore(Request $request): Response
    {
        try {
            $this->service->restore($request->routeInt('id'));
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'vehicles.index', ['status' => 'deleted'], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'vehicles.index', [], 'Car restored.');
    }
}
