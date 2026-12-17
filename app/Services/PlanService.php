<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\PlanRepository;
use App\Repositories\SchoolRepository;
use App\Support\Money;
use App\Support\Validator;

/**
 * Changing a school's plan (by its owner from Subscription, or by platform staff) and editing plans.
 * A change takes effect at once for features and limits, and for price from the next invoice.
 * A school can't move to a plan its branches or cars don't fit.
 */
final class PlanService
{
    public function __construct(
        private readonly PlanRepository $plans,
        private readonly SchoolRepository $schools,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return list<array<string, mixed>> */
    public function choices(): array
    {
        return $this->plans->all();
    }

    /** The reason a school does not fit a plan, or null when it fits. @param array<string, mixed> $plan @param array<string, int> $usage */
    public static function misfit(array $plan, array $usage): ?string
    {
        if ($plan['max_branches'] !== null && $usage['branches'] > (int) $plan['max_branches']) {
            return sprintf('The %s plan allows %d branch%s and the school has %d. Close branches first.', $plan['name'], $plan['max_branches'], (int) $plan['max_branches'] === 1 ? '' : 'es', $usage['branches']);
        }
        if ($plan['max_vehicles'] !== null && $usage['vehicles'] > (int) $plan['max_vehicles']) {
            return sprintf('The %s plan allows %d cars and the school has %d. Retire cars first.', $plan['name'], $plan['max_vehicles'], $usage['vehicles']);
        }
        return null;
    }

    /** The school owner moving their own school. */
    public function changeOwn(int $schoolId, string $planCode): array
    {
        $this->auth->require('subscription.change_plan');
        return $this->change($schoolId, $planCode);
    }

    /** Platform staff moving a school. */
    public function changeForSchool(int $schoolId, string $planCode): array
    {
        $this->auth->require('platform.schools.change_plan');
        return $this->change($schoolId, $planCode);
    }

    /** @return array<string, mixed> the new plan */
    private function change(int $schoolId, string $planCode): array
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $plan = $this->plans->findByCode($planCode);
        if ($plan === null || (int) $plan['is_active'] !== 1) {
            throw new ValidationException(['plan' => 'Choose a plan.']);
        }
        if ((int) $plan['id'] === (int) $school['plan_id']) {
            throw new ValidationException(['plan' => 'The school is on that plan already.']);
        }
        $why = self::misfit($plan, $this->schools->usageAcrossSchools($schoolId));
        if ($why !== null) {
            throw new ValidationException(['plan' => $why]);
        }
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, ['plan_id' => (int) $plan['id']]);
        $this->audit->record('change_plan', 'school', $schoolId, ['from' => $school['plan_code'], 'to' => $plan['code']], $schoolId);
        return $plan;
    }

    /** @param array<string, mixed> $input */
    public function update(int $planId, array $input): void
    {
        $this->auth->require('platform.plans.manage');
        $plan = $this->plans->find($planId) ?? throw HttpException::notFound();
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'a name', true, 100),
            'description' => $v->text('description', 'a description', false, 255),
            'price_per_branch' => $v->money('price_per_branch', 'a price', true, 0),
            'max_vehicles' => $v->integer('max_vehicles', 'a number of cars', 1, 1000, false),
            'max_branches' => $v->integer('max_branches', 'a number of branches', 1, 1000, false),
            'has_compliance' => $v->boolean('has_compliance') ? 1 : 0,
            'has_reports' => $v->boolean('has_reports') ? 1 : 0,
            'has_owner_dashboard' => $v->boolean('has_owner_dashboard') ? 1 : 0,
            'has_apply_pay' => $v->boolean('has_apply_pay') ? 1 : 0,
            'has_trust_sections' => $v->boolean('has_trust_sections') ? 1 : 0,
            'is_active' => $v->boolean('is_active') ? 1 : 0,
        ];
        $v->throwIfFailed();
        $values['price_per_branch'] = Money::toDecimal((int) $values['price_per_branch']);
        $this->plans->update($planId, $values);
        $changes = AuditService::diff(array_intersect_key($plan, $values), $values);
        $this->audit->record('update', 'plan', $planId, $changes === [] ? null : $changes, null);
    }
}
