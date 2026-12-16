<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\LogContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\Router;
use App\Core\Session;
use App\Core\TenantContext;
use App\Repositories\PermissionRepository;
use App\Repositories\SchoolRepository;
use App\Services\LegalService;
use App\Services\PermissionLoader;
use App\Services\PlanFeatures;

/**
 * Resolves the school from the {school} slug in the URL, checks the signed-in
 * user belongs to it, and loads their permissions for it. A user of another
 * school gets a 404, so school slugs can't be probed.
 *
 * Platform support who opened the school from the platform portal (session
 * `support_school_id`, permission platform.schools.impersonate) get a read-only view:
 * only the school's non-sensitive view permissions, and every form is refused.
 */
final class ResolveTenant implements Middleware
{
    /** What a suspended school can still open. */
    private const SUSPENDED_ROUTES = [
        'subscription.show', 'subscription.invoice', 'subscription.pay', 'subscription.stk',
        'account.password', 'account.password.update', 'logout', 'legal.accept', 'legal.accept.submit',
        'subscription.close', 'subscription.close.submit',
    ];

    /** What a school owner can open before accepting a newer version of the terms or privacy policy. */
    private const ACCEPT_ROUTES = [
        'legal.accept', 'legal.accept.submit', 'account.password', 'account.password.update', 'logout',
        'subscription.close', 'subscription.close.submit',
    ];

    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly Auth $auth,
        private readonly PermissionLoader $permissions,
        private readonly LogContext $log,
        private readonly Router $router,
        private readonly Session $session,
        private readonly PermissionRepository $permissionRepository,
        private readonly LegalService $legal,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $school = $this->schools->findBySlugForTenantResolution($request->route('school'));
        $user = $this->auth->user();
        if ($school !== null && $user !== null && $this->isSupportView($user, $school)) {
            return $this->supportView($request, $next, $user, $school);
        }
        if ($school === null || $user === null || $user['school_id'] === null || (int) $user['school_id'] !== (int) $school['id']) {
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
        // When the terms or privacy policy have a newer version (LEGAL_*_VERSION), the person who may
        // accept them for the school sees that page first. Others carry on as before.
        if ($this->auth->can('subscription.accept_terms')
            && !in_array($request->attribute('route_name'), self::ACCEPT_ROUTES, true)
            && $this->legal->needsAcceptance((int) $school['id'])) {
            return Response::redirect($this->router->url('legal.accept', ['school' => (string) $school['slug']]), $request);
        }
        return $next($request);
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $school
     */
    private function isSupportView(array $user, array $school): bool
    {
        if ($user['school_id'] !== null || (int) $this->session->get('support_school_id', 0) !== (int) $school['id']) {
            return false;
        }
        return array_key_exists('platform.schools.impersonate', $this->permissions->forUser($user));
    }

    /**
     * @param array<string, mixed> $user
     * @param array<string, mixed> $school
     */
    private function supportView(Request $request, callable $next, array $user, array $school): Response
    {
        $this->tenant->set(['support_view' => true] + $school);
        $this->log->schoolId = (int) $school['id'];
        $codes = array_fill_keys($this->permissionRepository->supportViewCodes(), null);
        $this->auth->login($user, PlanFeatures::filter($codes, $school));
        if (!$request->isGet() && $request->attribute('route_name') !== 'logout') {
            throw new HttpException(403, 'Support view is read-only. End it from the bar at the top to make changes in the platform portal.');
        }
        return $next($request);
    }
}
