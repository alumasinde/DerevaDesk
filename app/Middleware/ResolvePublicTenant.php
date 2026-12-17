<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\HttpException;
use App\Core\LogContext;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Repositories\SchoolRepository;

/**
 * For the public school page: resolves the {school} slug with nobody signed
 * in. Unlike the learner link, a suspended or closed school still resolves so
 * the page can show its plain "not taking online applications" notice.
 */
final class ResolvePublicTenant implements Middleware
{
    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly LogContext $log,
    ) {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $school = $this->schools->findBySlugForTenantResolution($request->route('school'));
        if ($school === null) {
            throw HttpException::notFound();
        }
        $this->tenant->set($school);
        $this->log->schoolId = (int) $school['id'];
        return $next($request);
    }
}
