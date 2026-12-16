<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Services\MpesaSettingsService;

/** A school's Daraja credentials (mpesa.credentials_manage). Secrets are never shown back. */
final class MpesaSettingsController
{
    public function __construct(
        private readonly Page $page,
        private readonly MpesaSettingsService $settings,
        private readonly LookupRepository $lookups,
    ) {
    }

    public function edit(Request $request): Response
    {
        return $this->page->render('mpesa/settings.twig', $this->data());
    }

    public function update(Request $request): Response
    {
        try {
            $this->settings->save($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'mpesa/settings.twig', $this->data(), $e);
        }
        return $this->page->redirect($request, 'mpesa.settings', [], 'M-Pesa settings saved.');
    }

    public function test(Request $request): Response
    {
        try {
            $message = $this->settings->test();
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'mpesa.settings', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'mpesa.settings', [], $message);
    }

    public function register(Request $request): Response
    {
        try {
            $this->settings->registerUrls();
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'mpesa.settings', [], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'mpesa.settings', [], 'M-Pesa will now send Paybill and Till payments here.');
    }

    /** @return array<string, mixed> */
    private function data(): array
    {
        return [
            'mpesa' => $this->settings->summary(),
            'environmentOptions' => $this->lookups->options('mpesa_environments'),
            'typeOptions' => $this->lookups->options('mpesa_shortcode_types'),
            'nav' => 'settings',
        ];
    }
}
