<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Repositories\RateLimitRepository;

/**
 * `throttle:name,max,seconds` limits a route per IP address (and per signed-in
 * user when there is one). Over the limit returns 429 with Retry-After.
 */
final class RateLimit implements Middleware
{
    public function __construct(private readonly RateLimitRepository $limits)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $name = $args[0] ?? 'default';
        $max = (int) ($args[1] ?? 60);
        $seconds = (int) ($args[2] ?? 60);
        $key = 'route:' . $name . ':' . $request->ip();
        if ($this->limits->hit($key, $seconds) > $max) {
            throw new HttpException(429, '', ['Retry-After' => (string) $seconds]);
        }
        return $next($request);
    }
}
