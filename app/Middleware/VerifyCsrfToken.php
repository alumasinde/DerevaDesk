<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Csrf;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;

/** Every POST, PUT, PATCH and DELETE needs the session's CSRF token (header or _token field). */
final class VerifyCsrfToken implements Middleware
{
    public function __construct(private readonly Csrf $csrf)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        if (!$request->isGet() && !$this->csrf->check($request)) {
            throw new HttpException(419);
        }
        return $next($request);
    }
}
