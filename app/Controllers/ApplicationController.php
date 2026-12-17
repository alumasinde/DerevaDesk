<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\ApplicationService;
use App\Services\PublicPageService;

/** Applications and enquiries from the public school page (docs/16). */
final class ApplicationController
{
    public function __construct(
        private readonly Page $page,
        private readonly ApplicationService $service,
        private readonly PublicPageService $pages,
    ) {
    }

    public function index(Request $request): Response
    {
        return $this->page->render('applications/index.twig', [
            'page' => $this->service->list($request->query, $request->int('page', 1)),
            'statusOptions' => $this->service->statusOptions(),
            'nav' => 'applications',
        ], ['results' => 'applications/_table.twig']);
    }

    public function show(Request $request): Response
    {
        return $this->page->render('applications/show.twig', ['application' => $this->service->find($request->routeInt('id')), 'nav' => 'applications']);
    }

    public function admit(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->admit($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'applications.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'applications.show', ['id' => $id], 'Admitted. The learner and enrolment are created and the deposit is on the account.');
    }

    public function reject(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->reject($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'applications/show.twig', ['application' => $this->service->find($id), 'nav' => 'applications'], $e);
        }
        return $this->page->redirect($request, 'applications.show', ['id' => $id], 'Application rejected.');
    }

    public function markPaid(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->markPaid($id);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'applications.show', ['id' => $id], $e->getMessage(), 'error');
        }
        return $this->page->redirect($request, 'applications.show', ['id' => $id], 'Deposit recorded. The application is ready to admit.');
    }

    // ---------------------------------------------------------------- enquiries

    public function enquiries(Request $request): Response
    {
        return $this->page->render('enquiries/index.twig', [
            'page' => $this->service->enquiryList($request->query, $request->int('page', 1)),
            'statusOptions' => $this->service->enquiryStatusOptions(),
            'nav' => 'enquiries',
        ], ['results' => 'enquiries/_table.twig']);
    }

    public function enquiryShow(Request $request): Response
    {
        return $this->page->render('enquiries/show.twig', [
            'enquiry' => $this->service->findEnquiry($request->routeInt('id')),
            'statusOptions' => $this->service->enquiryStatusOptions(),
            'nav' => 'enquiries',
        ]);
    }

    public function updateEnquiry(Request $request): Response
    {
        $id = $request->routeInt('id');
        try {
            $this->service->updateEnquiry($id, $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'enquiries/show.twig', [
                'enquiry' => $this->service->findEnquiry($id),
                'statusOptions' => $this->service->enquiryStatusOptions(),
                'nav' => 'enquiries',
            ], $e);
        }
        return $this->page->redirect($request, 'enquiries.show', ['id' => $id], 'Enquiry updated.');
    }

    // ---------------------------------------------------------------- page settings

    public function pageSettings(Request $request): Response
    {
        return $this->page->render('settings/public_page.twig', ['nav' => 'settings'] + $this->pages->pageSettingsData());
    }

    public function savePageSettings(Request $request): Response
    {
        try {
            $this->pages->saveSettings($request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'settings/public_page.twig', ['nav' => 'settings'] + $this->pages->pageSettingsData(), $e);
        }
        return $this->page->redirect($request, 'settings.public_page', [], 'Page settings saved.');
    }

    public function uploadPagePhotos(Request $request): Response
    {
        try {
            $saved = $this->pages->uploadPhotos($request->files['photos'] ?? []);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'settings.public_page', [], $e->errors['photos'] ?? 'The photos could not be saved.', 'error');
        }
        return $this->page->redirect($request, 'settings.public_page', [], $saved === 1 ? '1 photo added.' : $saved . ' photos added.');
    }

    public function uploadPageLogo(Request $request): Response
    {
        try {
            $this->pages->uploadLogo($request->files['logo'][0] ?? []);
        } catch (ValidationException $e) {
            return $this->page->redirect($request, 'settings.public_page', [], $e->errors['logo'] ?? 'The logo could not be saved.', 'error');
        }
        return $this->page->redirect($request, 'settings.public_page', [], 'Logo saved.');
    }

    public function deletePagePhoto(Request $request): Response
    {
        $this->pages->deletePhoto((int) $request->route('id'));
        return $this->page->redirect($request, 'settings.public_page', [], 'Photo removed.');
    }
}
