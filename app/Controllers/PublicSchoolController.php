<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\PublicPageService;

/**
 * The school's public site at /s/{school} (docs/16): a landing page plus
 * About, Courses, Apply, Check status and Contact pages. No login; the
 * public_tenant middleware resolves the school by slug. When the page is off,
 * every page shows the plain "not taking applications" notice.
 */
final class PublicSchoolController
{
    public function __construct(
        private readonly Page $page,
        private readonly PublicPageService $pages,
    ) {
    }

    /** @param array<string, mixed> $extra @return array<string, mixed> */
    private function data(string $nav, array $extra = []): array
    {
        return $this->pages->page() + ['nav' => $nav] + $extra;
    }

    /** Renders a site page, or the notice when the school is not published. */
    private function render(string $template, string $nav, array $extra = []): Response
    {
        $data = $this->data($nav, $extra);
        if (!$data['published']) {
            return $this->page->render('public/unpublished.twig', $data);
        }
        return $this->page->render($template, $data);
    }

    /** Like render(), for invalid-form re-renders. */
    private function renderInvalid(Request $request, string $template, string $nav, ValidationException $e, array $extra = []): Response
    {
        $data = $this->data($nav, $extra);
        if (!$data['published']) {
            return $this->page->render('public/unpublished.twig', $data);
        }
        return $this->page->invalid($request, $template, $data, $e);
    }

    private function preselect(Request $request): array
    {
        $course = (int) ($request->query['course'] ?? 0);
        return $course > 0 ? ['preselectCourse' => $course] : [];
    }

    public function home(Request $request): Response
    {
        return $this->render('public/home.twig', 'home');
    }

    public function about(Request $request): Response
    {
        $data = $this->data('about');
        if ($data['published'] && (int) ($data['settings']['show_about'] ?? 1) !== 1) {
            return $this->page->redirect($request, 'school.page');
        }
        if (!$data['published']) {
            return $this->page->render('public/unpublished.twig', $data);
        }
        return $this->page->render('public/about.twig', $data);
    }

    public function courses(Request $request): Response
    {
        return $this->render('public/courses.twig', 'courses');
    }

    public function applyForm(Request $request): Response
    {
        return $this->render('public/apply.twig', 'apply', $this->preselect($request));
    }

    public function contact(Request $request): Response
    {
        return $this->render('public/contact.twig', 'contact', $this->preselect($request));
    }

    public function check(Request $request): Response
    {
        return $this->render('public/check.twig', 'check', ['checked' => $this->pages->checkedApplications()]);
    }

    /** Serves a gallery photo. Files live outside the webroot and only exist while the page is published. */
    public function media(Request $request): Response
    {
        $file = $this->pages->photoFile((string) $request->route('file'));
        if ($file === null) {
            throw HttpException::notFound();
        }
        return new Response((string) file_get_contents($file['path']), 200, [
            'Content-Type' => $file['mime'],
            'Content-Length' => (string) filesize($file['path']),
            'Cache-Control' => 'public, max-age=31536000, immutable',
        ]);
    }

    public function enquire(Request $request): Response
    {
        try {
            $this->pages->enquire($request->body);
        } catch (ValidationException $e) {
            return $this->renderInvalid($request, 'public/contact.twig', 'contact', $e);
        }
        return $this->page->redirect($request, 'school.contact', [], 'Thanks! The school will call you back.');
    }

    public function apply(Request $request): Response
    {
        try {
            $application = $this->pages->apply($request->body);
        } catch (ValidationException $e) {
            return $this->renderInvalid($request, 'public/apply.twig', 'apply', $e);
        }
        $flash = isset($application['stk_error'])
            ? 'Application ' . $application['application_number'] . ' saved, but the M-Pesa prompt could not be sent: ' . $application['stk_error']
            : 'Application ' . $application['application_number'] . ' saved! ' . ($application['deposit_amount'] !== null && (float) $application['deposit_amount'] > 0 ? 'Check your phone and enter your M-Pesa PIN to pay the deposit.' : 'The school will call you about payment.');
        return $this->page->redirect($request, 'school.apply', [], $flash, isset($application['stk_error']) ? 'error' : 'success');
    }

    public function checkCode(Request $request): Response
    {
        try {
            $this->pages->sendCheckCode($request->body);
        } catch (ValidationException $e) {
            return $this->renderInvalid($request, 'public/check.twig', 'check', $e, ['codeSent' => true, 'checked' => $this->pages->checkedApplications()]);
        }
        return $this->page->redirect($request, 'school.check', [], 'We sent a code by SMS. Enter it to see your application.');
    }

    public function checkVerify(Request $request): Response
    {
        try {
            $this->pages->verifyCheckCode($request->body);
        } catch (ValidationException $e) {
            return $this->renderInvalid($request, 'public/check.twig', 'check', $e, ['codeSent' => true, 'checked' => $this->pages->checkedApplications()]);
        }
        return Response::hardRedirect($this->page->url('school.check'), $request);
    }
}
