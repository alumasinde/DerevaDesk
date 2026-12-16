<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\LogContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Repositories\UserRepository;

/**
 * Loads the signed-in user from the session. Guests go to the login page;
 * a user who must change their password can only reach that page and logout.
 */
final class Authenticate implements Middleware
{
    private const PASSWORD_ROUTES = ['account.password', 'account.password.update', 'platform.password', 'platform.password.update', 'logout'];

    public function __construct(
        private readonly Session $session,
        private readonly Auth $auth,
        private readonly UserRepository $users,
        private readonly Router $router,
        private readonly LogContext $log,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $userId = $this->session->get('user_id');
        $user = is_int($userId) ? $this->users->findForSessionAcrossSchools($userId) : null;
        if ($user === null) {
            $this->session->forget('user_id');
            if ($request->isGet() && !$request->isHtmx()) {
                $this->session->set('intended', $request->fullUrlPath());
            }
            return Response::hardRedirect($this->router->url('login'), $request);
        }
        $this->auth->login($user, []);
        $this->log->userId = (int) $user['id'];

        if ((int) $user['must_change_password'] === 1 && !in_array($request->attribute('route_name'), self::PASSWORD_ROUTES, true)) {
            $target = $user['school_slug'] === null
                ? $this->router->url('platform.password')
                : $this->router->url('account.password', ['school' => (string) $user['school_slug']]);
            return Response::redirect($target, $request);
        }
        return $next($request);
    }
}
