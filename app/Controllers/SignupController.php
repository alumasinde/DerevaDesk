<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\ValidationException;
use App\Services\AuthService;
use App\Services\SignupService;

/** Public sign-up: the form, the SMS code, then into the new school's set-up. */
final class SignupController
{
    private const SESSION_KEY = 'signup_id';

    public function __construct(
        private readonly Page $page,
        private readonly Router $router,
        private readonly Session $session,
        private readonly SignupService $signups,
        private readonly AuthService $auth,
    ) {
    }

    public function show(Request $request): Response
    {
        $this->signups->requireEnabled();
        return $this->page->render('signup/form.twig', $this->formData());
    }

    public function start(Request $request): Response
    {
        try {
            $id = $this->signups->start($request->body, $request->ip());
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'signup/form.twig', $this->formData(), $e);
        }
        $this->session->set(self::SESSION_KEY, $id);
        return Response::redirect($this->router->url('signup.confirm'), $request);
    }

    public function showConfirm(Request $request): Response
    {
        $this->signups->requireEnabled();
        $signup = $this->pendingOrNull();
        if ($signup === null) {
            return Response::redirect($this->router->url('signup'), $request);
        }
        return $this->page->render('signup/confirm.twig', ['signup' => $signup]);
    }

    public function confirm(Request $request): Response
    {
        $this->signups->requireEnabled();
        $signup = $this->pendingOrNull();
        if ($signup === null) {
            return Response::redirect($this->router->url('signup'), $request);
        }
        try {
            $school = $this->signups->confirm((int) $signup['id'], $request->string('code'));
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'signup/confirm.twig', ['signup' => $this->signups->pending((int) $signup['id']) ?? $signup], $e);
        }
        $this->session->forget(self::SESSION_KEY);
        $this->auth->signInAfterSignup($school['owner_id'], $school['school_id']);
        $this->session->flash('Your school is ready, with a free trial. These steps get you to your first learner.');
        return Response::hardRedirect($this->router->url('setup.show', ['school' => $school['slug']]), $request);
    }

    public function resend(Request $request): Response
    {
        $this->signups->requireEnabled();
        $signup = $this->pendingOrNull();
        if ($signup === null) {
            return Response::redirect($this->router->url('signup'), $request);
        }
        try {
            $this->signups->resend((int) $signup['id']);
        } catch (ValidationException $e) {
            return $this->page->invalid($request, 'signup/confirm.twig', ['signup' => $signup], $e);
        }
        $this->session->flash('We sent a new code.');
        return Response::redirect($this->router->url('signup.confirm'), $request);
    }

    /** @return array<string, mixed>|null */
    private function pendingOrNull(): ?array
    {
        $id = $this->session->get(self::SESSION_KEY);
        return $this->signups->pending(is_int($id) ? $id : null);
    }

    /** @return array<string, mixed> */
    private function formData(): array
    {
        return [
            'plans' => $this->signups->plans(),
            'defaultPlan' => $this->signups->defaultPlanId(),
        ];
    }
}
