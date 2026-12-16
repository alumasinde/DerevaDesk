<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\Request;
use App\Core\Response;

/** Route guard: `can:learners.view`. Several codes separated by | pass if any is held. */
final class RequirePermission implements Middleware
{
    public function __construct(private readonly Auth $auth)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $codes = explode('|', $args[0] ?? '');
        if (!$this->auth->canAny(...$codes)) {
            throw \App\Core\HttpException::forbidden();
        }
        return $next($request);
    }
}
