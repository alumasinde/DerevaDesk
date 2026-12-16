<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Jobs\StatusJob;
use App\Services\PlatformService;
use App\Services\StatusService;

/** The public status page, its JSON, the status job's readings and incidents posted by platform staff. */
final class StatusTest extends LessonsTestCase
{
    protected function tearDown(): void
    {
        @unlink(self::basePath() . '/storage/maintenance');
        parent::tearDown();
    }

    private function platformUser(string $role = 'platform_admin'): int
    {
        return $this->container()->get(PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(),
            'password' => self::PASSWORD, 'role' => $role, 'temporary' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function json(): array
    {
        $response = $this->get('/status.json');
        $this->assertStatus(200, $response);
        return json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
    }

    public function testThePublicPageAndJsonNeedNoSignIn(): void
    {
        $page = $this->get('/status');
        $this->assertStatus(200, $page);
        foreach (['App', 'M-Pesa payments', 'SMS sending', 'Past 14 days'] as $text) {
            self::assertStringContainsString($text, $page->body);
        }
        $json = $this->json();
        self::assertContains($json['status'], ['ok', 'degraded', 'down']);
        self::assertSame(['app', 'mpesa', 'sms'], array_column($json['components'], 'code'));

        // Open during maintenance, like sign-in and /health.
        touch(self::basePath() . '/storage/maintenance');
        $this->assertStatus(200, $this->get('/status'));
        $this->assertStatus(200, $this->get('/status.json'));
        $this->assertStatus(503, $this->get('/signup'));
    }

    public function testTheStatusJobKeepsReadingsForUptime(): void
    {
        $this->db->run('DELETE FROM status_samples');
        $summary = $this->container()->get(StatusJob::class)->run();
        self::assertSame('3 readings taken', $summary);
        self::assertSame(3, (int) $this->db->value('SELECT COUNT(*) FROM status_samples'));

        // A day of the SMS part down yesterday lowers its uptime; readings older than 90 days go.
        $sms = (int) $this->db->value("SELECT id FROM status_components WHERE code = 'sms'");
        $down = (int) $this->db->value("SELECT id FROM status_levels WHERE code = 'down'");
        $ok = (int) $this->db->value("SELECT id FROM status_levels WHERE code = 'ok'");
        $this->db->run('UPDATE status_samples SET status_level_id = ? WHERE status_component_id = ?', [$ok, $sms]);
        $this->db->run('INSERT INTO status_samples (status_component_id, status_level_id, sampled_at) VALUES (?, ?, ?)', [$sms, $down, gmdate('Y-m-d H:i:s', time() - 86400)]);
        $this->db->run('INSERT INTO status_samples (status_component_id, status_level_id, sampled_at) VALUES (?, ?, ?)', [$sms, $down, gmdate('Y-m-d H:i:s', time() - 91 * 86400)]);
        $page = $this->container()->get(StatusService::class)->page();
        $smsRow = array_values(array_filter($page['components'], static fn (array $c): bool => $c['code'] === 'sms'))[0];
        self::assertSame(50.0, $smsRow['uptime']);
        self::assertContains('down', $smsRow['days']);
        self::assertCount(StatusService::DAYS, $page['days']);

        $this->container()->get(StatusJob::class)->run();
        self::assertSame(0, (int) $this->db->value('SELECT COUNT(*) FROM status_samples WHERE sampled_at < ?', [gmdate('Y-m-d H:i:s', time() - 90 * 86400)]));
    }

    public function testPlatformStaffPostAndResolveIncidents(): void
    {
        $sms = (string) $this->db->value("SELECT id FROM status_components WHERE code = 'sms'");
        $down = (string) $this->db->value("SELECT id FROM status_levels WHERE code = 'down'");
        $investigating = (string) $this->db->value("SELECT id FROM status_incident_states WHERE code = 'investigating'");
        $resolved = (string) $this->db->value("SELECT id FROM status_incident_states WHERE code = 'resolved'");

        // Only platform staff with the permission manage incidents.
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(404, $this->get('/platform/status'));
        $this->signIn($this->platformUser('platform_support'));
        $this->assertStatus(403, $this->get('/platform/status'));

        $this->signIn($this->platformUser());
        $this->assertStatus(200, $this->get('/platform/status'));
        $this->assertStatus(422, $this->request('POST', '/platform/status', ['title' => '', 'body' => 'x', 'status_level_id' => $down, 'status_incident_state_id' => $investigating]));
        $this->assertStatus(303, $this->request('POST', '/platform/status', [
            'title' => 'Fake SMS provider outage', 'body' => 'Receipts and reminders are waiting and will go out once it is back.',
            'status_component_id' => $sms, 'status_level_id' => $down, 'status_incident_state_id' => $investigating,
        ]));
        $id = (int) $this->db->value("SELECT id FROM status_incidents WHERE title = 'Fake SMS provider outage'");

        $json = $this->json();
        self::assertSame('down', $json['status']);
        $smsRow = array_values(array_filter($json['components'], static fn (array $c): bool => $c['code'] === 'sms'))[0];
        self::assertSame('down', $smsRow['status']);
        self::assertSame('Fake SMS provider outage', $smsRow['detail']);
        self::assertNull($json['incidents'][0]['resolved_at']);
        self::assertStringContainsString('Fake SMS provider outage', $this->get('/status')->body);

        $this->assertStatus(200, $this->get('/platform/status/' . $id . '/edit'));
        $this->assertStatus(303, $this->request('POST', '/platform/status/' . $id, [
            'title' => 'Fake SMS provider outage', 'body' => 'Fixed. Waiting messages went out.',
            'status_component_id' => $sms, 'status_level_id' => $down, 'status_incident_state_id' => $resolved,
        ]));
        $json = $this->json();
        self::assertNotNull($json['incidents'][0]['resolved_at']);
        self::assertNotSame('Fake SMS provider outage', array_values(array_filter($json['components'], static fn (array $c): bool => $c['code'] === 'sms'))[0]['detail']);
        self::assertSame(1, (int) $this->db->value("SELECT COUNT(*) FROM audit_log a JOIN audit_actions x ON x.id = a.audit_action_id WHERE x.code = 'resolve' AND a.subject_type = 'status_incident' AND a.subject_id = ?", [$id]));

        $this->assertStatus(303, $this->request('POST', '/platform/status/' . $id . '/delete'));
        self::assertSame([], $this->json()['incidents']);
        $this->assertStatus(404, $this->get('/platform/status/' . $id . '/edit'));
    }
}
