<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Core\Auth;
use App\Core\Config;
use App\Core\HttpException;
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
        private readonly Config $config,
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
        return $this->view->page('auth/login.twig', ['demo_roles' => $this->demoRoles()]);
    }

    public function login(Request $request): Response
    {
        try {
            $user = $this->authService->attempt($request->string('identifier'), (string) $request->input('password', ''), $request->ip());
        } catch (ValidationException $e) {
            return $this->view->page('auth/login.twig', ['errors' => $e->errors, 'old' => ['identifier' => $request->string('identifier')], 'demo_roles' => $this->demoRoles()], [], 422);
        }
        $intended = (string) $this->session->get('intended', '');
        $this->session->forget('intended');
        // Platform staff (no school) land in the platform portal, school staff in their school.
        $prefix = $user['school_slug'] === null ? '/platform' : '/s/' . $user['school_slug'] . '/app';
        $target = str_starts_with($intended, $prefix) ? $intended : $this->landing($user);
        return Response::hardRedirect($target, $request);
    }

    /**
     * One-tap sign-in on a demo box (APP_DEMO=1): a role button on the login page
     * stands in for the password and signs in the demo school's matching account.
     */
    public function demoLogin(Request $request): Response
    {
        if (!$this->config->bool('APP_DEMO')) {
            throw HttpException::notFound();
        }
        try {
            $user = $this->authService->attemptDemo($request->string('demo_role'));
        } catch (ValidationException $e) {
            return $this->view->page('auth/login.twig', ['errors' => $e->errors, 'demo_roles' => $this->demoRoles()], [], 422);
        }
        return Response::hardRedirect($this->landing($user), $request);
    }

    /** The role buttons the login page shows in demo mode. @return list<array{role: string, label: string, blurb: string, icon: string}> */
    private function demoRoles(): array
    {
        if (!$this->config->bool('APP_DEMO')) {
            return [];
        }
        return [
            ['role' => 'administrator', 'label' => 'Administrator', 'blurb' => 'Runs the whole school: learners, staff, money and settings.', 'icon' => 'staff'],
            ['role' => 'finance', 'label' => 'Finance', 'blurb' => 'Records payments, receipts and M-Pesa, and chases balances.', 'icon' => 'payments'],
            ['role' => 'tutor', 'label' => 'Tutor', 'blurb' => 'The instructor view: today\'s lessons and learners.', 'icon' => 'instructors'],
        ];
    }

    public function showPlatformLogin(Request $request): Response
    {
        return $this->view->page('auth/platform_login.twig');
    }

    /** The platform sign-in at ADMIN_URL: only platform staff (no school) may enter here. */
    public function platformLogin(Request $request): Response
    {
        try {
            $user = $this->authService->attempt($request->string('identifier'), (string) $request->input('password', ''), $request->ip());
        } catch (ValidationException $e) {
            return $this->view->page('auth/platform_login.twig', ['errors' => $e->errors, 'old' => ['identifier' => $request->string('identifier')]], [], 422);
        }
        if ($user['school_slug'] !== null) {
            // A school account tried the staff door: sign it back out and send
            // it to the school login so the portal keeps its own entrance.
            $this->session->forget('user_id');
            $this->session->forget('pw_stamp');
            return $this->view->page('auth/platform_login.twig', [
                'errors' => ['_form' => 'That is a school account. Sign in on the main login page instead.'],
                'old' => ['identifier' => $request->string('identifier')],
            ], [], 422);
        }
        $intended = (string) $this->session->get('intended', '');
        $this->session->forget('intended');
        $target = str_starts_with($intended, '/platform') ? $intended : $this->router->url('platform.overview');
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
        $route = $user !== null && $user['school_id'] === null ? 'platform.login' : 'login';
        return Response::hardRedirect($this->router->url($route), $request);
    }
}
