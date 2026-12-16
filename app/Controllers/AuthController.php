<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\ValidationException;
use App\Core\View;
use App\Repositories\UserRepository;
use App\Services\AuthService;

final class AuthController
{
    public function __construct(
        private readonly View $view,
        private readonly Router $router,
        private readonly Session $session,
        private readonly AuthService $authService,
        private readonly UserRepository $users,
        private readonly Auth $auth,
    ) {
    }

    public function home(Request $request): Response
    {
        $userId = $this->session->get('user_id');
        $user = is_int($userId) ? $this->users->findForSessionAcrossSchools($userId) : null;
        if ($user !== null) {
            return Response::redirect($this->landing($user), $request);
        }
        return Response::redirect($this->router->url('login'), $request);
    }

    public function showLogin(Request $request): Response
    {
        return $this->view->page('auth/login.twig');
    }

    public function login(Request $request): Response
    {
        try {
            $user = $this->authService->attempt($request->string('identifier'), (string) $request->input('password', ''), $request->ip());
        } catch (ValidationException $e) {
            return $this->view->page('auth/login.twig', ['errors' => $e->errors, 'old' => ['identifier' => $request->string('identifier')]], [], 422);
        }
        $intended = (string) $this->session->get('intended', '');
        $this->session->forget('intended');
        // Platform staff (no school) land in the platform portal, school staff in their school.
        $prefix = $user['school_slug'] === null ? '/platform' : '/s/' . $user['school_slug'] . '/app';
        $target = str_starts_with($intended, $prefix) ? $intended : $this->landing($user);
        return Response::hardRedirect($target, $request);
    }

    /** @param array<string, mixed> $user */
    private function landing(array $user): string
    {
        return $user['school_slug'] === null
            ? $this->router->url('platform.overview')
            : $this->router->url('school.dashboard', ['school' => $user['school_slug']]);
    }

    public function logout(Request $request): Response
    {
        $user = $this->auth->user();
        $this->authService->logout($this->auth->id(), $user !== null && $user['school_id'] !== null ? (int) $user['school_id'] : null);
        $this->session->flash('You have logged out.');
        return Response::hardRedirect($this->router->url('login'), $request);
    }
}
