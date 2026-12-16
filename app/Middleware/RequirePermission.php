<?php

declare(strict_types=1);

namespace App\Middleware;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Services\PlanFeatures;

/**
 * Route guard: `can:learners.view`. Several codes separated by | pass if any is held.
 * When the school's plan leaves the feature out, the 403 says so.
 */
final class RequirePermission implements Middleware
{
    public function __construct(private readonly Auth $auth, private readonly TenantContext $tenant)
    {
    }

    public function handle(Request $request, callable $next, string ...$args): Response
    {
        $codes = explode('|', $args[0] ?? '');
        if (!$this->auth->canAny(...$codes)) {
            throw new HttpException(403, $this->planMessage($codes) ?? '');
        }
        return $next($request);
    }

    /** @param list<string> $codes */
    private function planMessage(array $codes): ?string
    {
        if (!$this->tenant->has()) {
            return null;
        }
        $school = $this->tenant->school();
        foreach ($codes as $code) {
            $feature = PlanFeatures::blockedFeature($code, $school);
            if ($feature !== null) {
                return sprintf('The %s plan does not include %s. The school owner can change plan on the Subscription page.', $school['plan_name'] ?? 'current', $feature);
            }
        }
        return null;
    }
}
