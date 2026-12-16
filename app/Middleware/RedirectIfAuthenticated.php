<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Repositories\UserRepository;

/** Sends a signed-in user away from the login page to their school. */
final class RedirectIfAuthenticated implements Middleware
{
    public function __construct(private readonly Session $session, private readonly UserRepository $users, private readonly Router $router)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $userId = $this->session->get('user_id');
        $user = is_int($userId) ? $this->users->findForSessionAcrossSchools($userId) : null;
        if ($user !== null && $user['school_slug'] !== null) {
            return Response::redirect($this->router->url('school.dashboard', ['school' => $user['school_slug']]), $request);
        }
        return $next($request);
    }
}
