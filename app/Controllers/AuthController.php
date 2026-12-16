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
        if ($user !== null && $user['school_slug'] !== null) {
            return Response::redirect($this->router->url('school.dashboard', ['school' => $user['school_slug']]), $request);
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
        if ($user['school_slug'] === null) {
            // Platform staff: their portal arrives in phase 5.
            $this->session->clear();
            return $this->view->page('auth/login.twig', ['errors' => ['_form' => 'The platform portal is not ready yet.']], [], 422);
        }
        $intended = (string) $this->session->get('intended', '');
        $this->session->forget('intended');
        $prefix = '/s/' . $user['school_slug'] . '/app';
        $target = str_starts_with($intended, $prefix) ? $intended : $this->router->url('school.dashboard', ['school' => $user['school_slug']]);
        return Response::hardRedirect($target, $request);
    }

    public function logout(Request $request): Response
    {
        $user = $this->auth->user();
        $this->authService->logout($this->auth->id(), $user !== null && $user['school_id'] !== null ? (int) $user['school_id'] : null);
        $this->session->flash('You have logged out.');
        return Response::hardRedirect($this->router->url('login'), $request);
    }
}
