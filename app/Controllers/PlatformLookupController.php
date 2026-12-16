<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\LookupService;

/** Lookup lists in the platform portal: rename, reorder, and on open lists add and switch off values. */
final class PlatformLookupController
{
    public function __construct(private readonly Page $page, private readonly LookupService $service)
    {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('platform/lookups/index.twig', ['lists' => $this->service->lists(), 'nav' => 'lookups']);
    }

    public function show(Request $request): Response
    {
        return $this->page->render('platform/lookups/show.twig', $this->data($request->route('table')));
    }

    public function store(Request $request): Response
    {
        $key = $request->route('table');
        try {
            $this->service->add($key, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/lookups/show.twig', $this->data($key), $e);
        }
        return $this->page->redirect($request, 'platform.lookups.show', ['table' => $key], 'Value added.');
    }

    public function edit(Request $request): Response
    {
        $key = $request->route('table');
        return $this->page->render('platform/lookups/edit.twig', ['list' => $this->service->list($key), 'value' => $this->service->value($key, $request->routeInt('id')), 'nav' => 'lookups']);
    }

    public function update(Request $request): Response
    {
        $key = $request->route('table');
        $id = $request->routeInt('id');
        try {
            $this->service->change($key, $id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'platform/lookups/edit.twig', ['list' => $this->service->list($key), 'value' => $this->service->value($key, $id), 'nav' => 'lookups'], $e);
        }
        return $this->page->redirect($request, 'platform.lookups.show', ['table' => $key], 'Value saved.');
    }

    /** @return array<string, mixed> */
    private function data(string $key): array
    {
        return ['list' => $this->service->list($key), 'values' => $this->service->values($key), 'nav' => 'lookups'];
    }
}
