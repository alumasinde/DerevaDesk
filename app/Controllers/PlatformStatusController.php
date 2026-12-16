<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\StatusService;

/** Incidents on the public status page, posted by platform staff (platform.status_page.manage). */
final class PlatformStatusController
{
    public function __construct(
        private readonly Page $page,
        private readonly StatusService $status,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('platform/status/index.twig', $this->indexData($request));
    }

    public function store(Request $request): Response
    {
        try {
            $this->status->createIncident($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/status/index.twig', $this->indexData($request), $e);
        }
        return $this->page->redirect($request, 'platform.status', [], 'Incident posted on the status page.');
    }

    public function edit(Request $request): Response
    {
        $incident = $this->status->incident($request->routeInt('id'));
        return $this->page->render('platform/status/edit.twig', ['incident' => $incident, 'choices' => $this->status->choices(), 'nav' => 'status']);
    }

    public function update(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->status->updateIncident($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/status/edit.twig', ['incident' => $this->status->incident($id), 'choices' => $this->status->choices(), 'nav' => 'status'], $e);
        }
        return $this->page->redirect($request, 'platform.status', [], 'Incident updated.');
    }

    public function delete(Request $request): Response
    {
        $this->status->deleteIncident($request->routeInt('id'));
        return $this->page->redirect($request, 'platform.status', [], 'Incident removed from the status page.');
    }

    /** @return array<string, mixed> */
    private function indexData(Request $request): array
    {
        return [
            'incidents' => $this->status->incidentsPage(max(1, $request->int('page', 1))),
            'choices' => $this->status->choices(),
            'status' => $this->status->page(),
            'nav' => 'status',
        ];
    }
}
