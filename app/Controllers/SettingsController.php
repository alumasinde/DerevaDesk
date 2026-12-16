<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\ComplianceService;
use App\Services\SettingsService;

final class SettingsController
{
    public function __construct(
        private readonly Page $page,
        private readonly SettingsService $settings,
        private readonly TenantContext $tenant,
        private readonly ComplianceService $compliance,
    )
    {
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('settings/edit.twig', ['settings' => $this->settings->all(), 'nav' => 'settings']);
    }

    public function update(Request $request): Response
    {
        try {
            $this->settings->update($request->body);
            $this->compliance->sync();
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'settings/edit.twig', ['settings' => $this->settings->all(), 'nav' => 'settings'], $e);
        }
        return $this->page->redirect($request, 'settings.edit', [], 'Settings saved.');
    }
}
