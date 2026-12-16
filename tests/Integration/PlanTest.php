<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\ValidationException;
use App\Jobs\ExpiryAlertsJob;
use App\Services\BranchService;

/** Plan features: what each plan switches on, enforced for every role of the school. */
final class PlanTest extends LessonsTestCase
{
    private function usePlan(string $code): void
    {
        $this->db->run('UPDATE schools SET plan_id = (SELECT id FROM plans WHERE code = ?) WHERE id = ?', [$code, $this->school['school_id']]);
    }

    public function testStarterLeavesOutComplianceAndReportsWithAPlanMessage(): void
    {
        $this->usePlan('starter');
        $this->signIn($this->school['owner_id']);

        $page = $this->get($this->base . '/compliance');
        $this->assertStatus(403, $page);
        self::assertStringContainsString('The Starter plan does not include compliance alerts', $page->body);
        $this->assertStatus(403, $this->get($this->base . '/reports'));

        $dashboard = $this->get($this->base);
        $this->assertStatus(200, $dashboard);
        self::assertStringNotContainsString('href="' . $this->base . '/compliance"', $dashboard->body, 'the menu follows the plan');
        self::assertStringNotContainsString('/dashboard/trends', $dashboard->body);

        $this->usePlan('standard');
        $this->assertStatus(200, $this->get($this->base . '/compliance'), 'a plan change applies on the next request');
        $this->assertStatus(200, $this->get($this->base . '/reports'));
    }

    public function testStarterAllowsOneBranch(): void
    {
        $this->usePlan('starter');
        try {
            $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Second branch']);
            self::fail('Starter allows one branch');
        } catch (ValidationException $e) {
            self::assertStringContainsString('allows 1 branch', $e->errors['_form']);
        }
        $this->usePlan('standard');
        self::assertGreaterThan(0, $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Second branch']));
    }

    public function testTheBranchTableNeedsTheMultiBranchPlan(): void
    {
        $this->actingAs($this->school['owner_id'])->get(BranchService::class)->create(['name' => 'Other branch']);
        $this->signIn($this->school['owner_id']);
        self::assertStringNotContainsString('/dashboard/branches', $this->get($this->base)->body);
        $this->assertStatus(404, $this->get($this->base . '/dashboard/branches'));

        $this->usePlan('multi_branch');
        self::assertStringContainsString('/dashboard/branches', $this->get($this->base)->body);
        $this->assertStatus(200, $this->get($this->base . '/dashboard/branches'));
    }

    public function testComplianceAlertsSkipSchoolsWithoutCompliance(): void
    {
        $this->usePlan('starter');
        $this->vehicle('TST 501A', 'B2', null, ['insurance_expires_on' => gmdate('Y-m-d', strtotime('-3 days'))]);
        $this->db->run('DELETE FROM alerts WHERE school_id = ?', [$this->school['school_id']]);
        $this->container()->get(ExpiryAlertsJob::class)->run();
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM alerts WHERE school_id = ?', [$this->school['school_id']]));
    }
}
