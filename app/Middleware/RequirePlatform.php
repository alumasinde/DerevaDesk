<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Services\PermissionLoader;

/**
 * Guards the platform portal (/platform). Only platform staff (users with no school)
 * get in; anyone else gets a 404, so the portal can't be found from a school account.
 * Loads the platform permissions for the `can:` checks that follow.
 */
final class RequirePlatform implements Middleware
{
    public function __construct(private readonly Auth $auth, private readonly PermissionLoader $permissions)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $user = $this->auth->user();
        if ($user === null || $user['school_id'] !== null) {
            throw HttpException::notFound();
        }
        $this->auth->login($user, $this->permissions->forUser($user));
        return $next($request);
    }
}
