<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\ValidationException;
use App\Services\LearnerLinkService;
use App\Services\StkPushService;

/** The learner's own page behind their link and one-time code. */
final class LearnerPortalController
{
    public function __construct(
        private readonly Page $page,
        private readonly LearnerLinkService $links,
        private readonly StkPushService $stk,
    ) {
    }

    /** @param array<string, mixed> $link @return array<string, mixed> */
    private function data(Request $request, array $link): array
    {
        $open = $this->links->isOpen($link);
        return [
            'link' => $link,
            'token' => $request->route('token'),
            'open' => $open,
            'enrolments' => $open ? $this->links->enrolments($link) : [],
            'canPay' => $open && $this->stk->isConfigured(),
            'codeSent' => $link['code_expires_at'] !== null && strtotime($link['code_expires_at'] . ' UTC') > time(),
        ];
    }

    public function show(Request $request): Response
    {
        $link = $this->links->open($request->route('token'));
        return $this->page->render('portal/show.twig', $this->data($request, $link));
    }

    public function sendCode(Request $request): Response
    {
        $link = $this->links->open($request->route('token'));
        try {
            $this->links->sendCode($link);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'portal/show.twig', $this->data($request, $link), $e);
        }
        return $this->page->redirect($request, 'learner.link', ['token' => $request->route('token')], 'We sent a code by SMS to your phone.');
    }

    public function verify(Request $request): Response
    {
        $link = $this->links->open($request->route('token'));
        try {
            $this->links->verify($link, $request->string('code'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'portal/show.twig', $this->data($request, $this->links->open($request->route('token'))), $e);
        }
        // The session id changed: a full load gives the page its new form token.
        return Response::hardRedirect($this->page->url('learner.link', ['token' => $request->route('token')]), $request);
    }

    public function pay(Request $request): Response
    {
        $link = $this->links->open($request->route('token'));
        try {
            $this->links->pay($link, $request->routeInt('enrolmentId'), $request->body);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'portal/show.twig', $this->data($request, $link) + ['payFor' => $request->routeInt('enrolmentId')], $e);
        }
        return $this->page->redirect($request, 'learner.link', ['token' => $request->route('token')], 'Check your phone and enter your M-Pesa PIN to pay.');
    }
}
