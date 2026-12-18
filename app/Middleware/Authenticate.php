<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Config;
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
        private readonly Config $config,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $userId = $this->session->get('user_id');
        $user = is_int($userId) ? $this->users->findForSessionAcrossSchools($userId) : null;
        if ($user !== null && !$this->sessionStillValid($user)) {
            $this->session->clear();
            $user = null;
        }
        if ($user === null) {
            $this->session->forget('user_id');
            if ($request->isGet() && !$request->isHtmx()) {
                $this->session->set('intended', $request->fullUrlPath());
            }
            $loginRoute = str_starts_with((string) $request->attribute('route_name'), 'platform.') ? 'platform.login' : 'login';
            return Response::hardRedirect($this->router->url($loginRoute), $request);
        }
        $this->auth->login($user, []);
        $this->log->userId = (int) $user['id'];

        // Demo boxes refuse password changes, so the forced change page would be a dead end.
        if ((int) $user['must_change_password'] === 1 && !$this->config->bool('APP_DEMO') && !in_array($request->attribute('route_name'), self::PASSWORD_ROUTES, true)) {
            $target = $user['school_slug'] === null
                ? $this->router->url('platform.password')
                : $this->router->url('account.password', ['school' => (string) $user['school_slug']]);
            return Response::redirect($target, $request);
        }
        return $next($request);
    }

    /**
     * Ends the session after SESSION_LIFETIME_MINUTES without a request, or once the
     * password has changed since this session signed in (a reset by the owner included).
     *
     * @param array<string, mixed> $user
     */
    private function sessionStillValid(array $user): bool
    {
        $now = time();
        $stamp = Auth::passwordStamp((string) $user['password_hash']);
        $lastSeen = $this->session->get('last_seen');
        $idle = max(5, $this->config->int('SESSION_LIFETIME_MINUTES', 480)) * 60;
        if (is_int($lastSeen) && $now - $lastSeen > $idle) {
            return false;
        }
        $known = $this->session->get('pw_stamp');
        if (is_string($known) && !hash_equals($known, $stamp)) {
            return false;
        }
        // Sessions from before these checks existed are stamped on their next request.
        $this->session->set('pw_stamp', $stamp);
        $this->session->set('last_seen', $now);
        return true;
    }
}
