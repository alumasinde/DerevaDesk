<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\LogContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Services\PermissionLoader;

/**
 * Resolves the school from the {school} slug in the URL, checks the signed-in
 * user belongs to it, and loads their permissions for it. A user of another
 * school gets a 404, so school slugs can't be probed.
 */
final class ResolveTenant implements Middleware
{
    /** What a suspended school can still open. */
    private const SUSPENDED_ROUTES = [
        'subscription.show', 'subscription.invoice', 'subscription.pay', 'subscription.stk',
        'account.password', 'account.password.update', 'logout',
    ];

    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly Auth $auth,
        private readonly PermissionLoader $permissions,
        private readonly LogContext $log,
        private readonly Router $router,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $school = $this->schools->findBySlugForTenantResolution($request->route('school'));
        $user = $this->auth->user();
        if ($school === null || $user === null || (int) $user['school_id'] !== (int) $school['id']) {
            throw HttpException::notFound();
        }
        if ($school['status_code'] === 'cancelled') {
            throw new HttpException(403, 'This school account is closed. Contact support to restore access.');
        }
        $this->tenant->set($school);
        $this->log->schoolId = (int) $school['id'];
        $this->auth->login($user, $this->permissions->forUser($user));
        if ($school['status_code'] === 'suspended' && !in_array($request->attribute('route_name'), self::SUSPENDED_ROUTES, true)) {
            // A suspended school keeps only its Subscription page, so the owner can pay and lift the suspension.
            if ($this->auth->can('subscription.view')) {
                return Response::redirect($this->router->url('subscription.show', ['school' => (string) $school['slug']]), $request);
            }
            throw new HttpException(403, 'This school account is suspended. The school owner can restore it from the Subscription page.');
        }
        return $next($request);
    }
}
