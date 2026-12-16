<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\LogContext;
use App\Core\Request;
use App\Core\Response;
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
    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly Auth $auth,
        private readonly PermissionLoader $permissions,
        private readonly LogContext $log,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $school = $this->schools->findBySlugForTenantResolution($request->route('school'));
        $user = $this->auth->user();
        if ($school === null || $user === null || (int) $user['school_id'] !== (int) $school['id']) {
            throw HttpException::notFound();
        }
        if (in_array($school['status_code'], ['suspended', 'cancelled'], true)) {
            throw new HttpException(403, 'This school account is ' . $school['status_code'] . '. Contact support to restore access.');
        }
        $this->tenant->set($school);
        $this->log->schoolId = (int) $school['id'];
        $this->auth->login($user, $this->permissions->forUser($user));
        return $next($request);
    }
}
