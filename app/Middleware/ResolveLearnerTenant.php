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
 * For the learner's own link: resolves the school from the {school} slug with
 * nobody signed in. The link token, checked by the controller, is the access.
 */
final class ResolveLearnerTenant implements Middleware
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
        if ($school === null || in_array($school['status_code'], ['suspended', 'cancelled'], true)) {
            throw HttpException::notFound();
        }
        $this->tenant->set($school);
        $this->log->schoolId = (int) $school['id'];
        return $next($request);
    }
}
