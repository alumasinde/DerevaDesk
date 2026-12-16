<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Core\Config;
use App\Core\ValidationException;
use App\Jobs\RetentionJob;
use App\Services\LearnerService;
use App\Services\PaymentService;
use App\Services\PlatformService;

/**
 * The terms and privacy pages, accepting a new version, marketing consent, guardian consent for
 * learners under 18, erasing a learner, and closing a school's account. All names and numbers are made up.
 */
final class PrivacyTest extends LessonsTestCase
{
    protected function tearDown(): void
    {
        $this->kernel->override(Config::class, null);
        parent::tearDown();
    }

    private function config(array $values): void
    {
        $this->kernel->override(Config::class, $this->kernel->config->with($values));
    }

    private function audits(string $action, int $schoolId): int
    {
        return (int) $this->db->value(
            'SELECT COUNT(*) FROM audit_log a JOIN audit_actions x ON x.id = a.audit_action_id WHERE x.code = ? AND a.school_id = ?',
            [$action, $schoolId],
        );
    }

    public function testTheTermsAndPrivacyPagesAreOpenToAllAndMarkWhatIsNotFilledIn(): void
    {
        $this->config(['LEGAL_COMPANY_ADDRESS' => 'Fake House, Faketown', 'LEGAL_COMPANY_REGISTRATION_NO' => '']);
        $terms = $this->get('/terms');
        $this->assertStatus(200, $terms);
        self::assertStringContainsString('Fake House, Faketown', $terms->body);
        self::assertStringContainsString('<mark', $terms->body);
        self::assertStringContainsString('COMPANY_REGISTRATION_NO', $terms->body);
        $privacy = $this->get('/privacy');
        $this->assertStatus(200, $privacy);
        self::assertStringContainsString('Data Protection Act', $privacy->body);
        self::assertStringContainsString('/terms', $this->get('/login')->body);
    }

    public function testOwnersAcceptANewVersionOnceAndOtherStaffAreNotStopped(): void
    {
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(200, $this->get($this->base), 'Draft versions ask nobody to accept.');

        $this->config(['LEGAL_TERMS_VERSION' => '2027-01', 'LEGAL_PRIVACY_VERSION' => '2027-01']);
        $page = $this->get($this->base);
        $this->assertStatus(303, $page);
        self::assertSame($this->base . '/terms/accept', $page->headers['Location']);
        $this->assertStatus(200, $this->get($this->base . '/terms/accept'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/terms/accept', []));
        $this->assertStatus(303, $this->request('POST', $this->base . '/terms/accept', ['accept_terms' => '1']));
        $this->assertStatus(200, $this->get($this->base));
        self::assertSame(2, (int) $this->db->value("SELECT COUNT(*) FROM legal_acceptances WHERE school_id = ? AND version = '2027-01'", [$this->school['school_id']]));
        self::assertSame(1, $this->audits('accept_terms', $this->school['school_id']));

        // A branch manager can't accept for the school, so they are not held up.
        $this->sessionData = [];
        $this->config(['LEGAL_TERMS_VERSION' => '2027-02']);
        $this->signIn($this->staff('branch_manager', $this->school['branch_id']));
        $this->assertStatus(200, $this->get($this->base));
    }

    public function testMarketingMessagesAreOffUntilTheUserTicksTheBox(): void
    {
        $owner = $this->school['owner_id'];
        self::assertSame('0', (string) $this->db->value('SELECT marketing_opt_in FROM users WHERE id = ?', [$owner]));
        $this->signIn($owner);
        $this->assertStatus(303, $this->request('POST', $this->base . '/account/marketing', ['marketing_opt_in' => '1']));
        self::assertSame('1', (string) $this->db->value('SELECT marketing_opt_in FROM users WHERE id = ?', [$owner]));
        $this->assertStatus(303, $this->request('POST', $this->base . '/account/marketing', []));
        self::assertSame('0', (string) $this->db->value('SELECT marketing_opt_in FROM users WHERE id = ?', [$owner]));
        self::assertSame(2, $this->audits('marketing_change', $this->school['school_id']));
    }

    public function testALearnerUnder18NeedsAParentOrGuardianWhoAgreed(): void
    {
        $service = $this->actingAs($this->school['owner_id'])->get(LearnerService::class);
        $child = [
            'branch_id' => (string) $this->school['branch_id'], 'first_name' => 'Young', 'last_name' => 'Learner',
            'phone' => $this->uniquePhone(), 'date_of_birth' => gmdate('Y-m-d', strtotime('-17 years')),
        ];
        try {
            $service->create($child);
            self::fail('A learner under 18 was added without a guardian.');
        } catch (ValidationException $e) {
            self::assertArrayHasKey('guardian_first_name', $e->errors);
            self::assertArrayHasKey('guardian_consent', $e->errors);
        }
        $guardian = [
            'guardian_first_name' => 'Parent', 'guardian_last_name' => 'Learner', 'guardian_phone' => $this->uniquePhone(),
            'guardian_relationship_id' => (string) $this->lookup('guardian_relationships', 'parent'),
        ];
        try {
            $service->create($child + $guardian);
            self::fail('A learner under 18 was added without consent.');
        } catch (ValidationException $e) {
            self::assertSame(['guardian_consent'], array_keys($e->errors));
        }
        $id = $service->create($child + $guardian + ['guardian_consent' => '1'])['id'];
        $row = $this->db->one('SELECT * FROM learners WHERE id = ?', [$id]);
        self::assertSame('Parent', $row['guardian_first_name']);
        self::assertNotNull($row['guardian_consent_at']);
        self::assertSame($this->school['owner_id'], (int) $row['guardian_consent_by_user_id']);

        // Saving again keeps the date consent was first recorded.
        $this->db->run("UPDATE learners SET guardian_consent_at = '2026-01-01 08:00:00' WHERE id = ?", [$id]);
        $service->update($id, $child + $guardian + ['guardian_consent' => '1']);
        self::assertSame('2026-01-01 08:00:00', $this->db->value('SELECT guardian_consent_at FROM learners WHERE id = ?', [$id]));

        // An adult keeps no guardian details.
        $adult = $service->create(['date_of_birth' => '1990-05-01', 'phone' => $this->uniquePhone()] + $guardian + $child)['id'];
        self::assertNull($this->db->value('SELECT guardian_first_name FROM learners WHERE id = ?', [$adult]));

        // The form shows the guardian section.
        $this->signIn($this->school['owner_id']);
        self::assertStringContainsString('Parent or guardian', $this->get($this->base . '/learners/new')->body);
        self::assertStringContainsString('Consent', $this->get($this->base . '/learners/' . $id)->body);
    }

    public function testErasingALearnerRemovesTheirDetailsAndKeepsThePayments(): void
    {
        $enrolmentId = $this->enrolment();
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolmentId]);
        $learner = $this->db->one('SELECT * FROM learners WHERE id = ?', [$learnerId]);
        $c = $this->actingAs($this->school['owner_id']);
        $paymentId = $c->get(PaymentService::class)->record($enrolmentId, [
            'amount' => '2500', 'payment_method_id' => (string) $this->lookup('payment_methods', 'cash'), 'note' => 'Paid by Sample at the desk',
        ]);
        $receipt = $this->db->value('SELECT receipt_no FROM payments WHERE id = ?', [$paymentId]);
        $this->db->run(
            "INSERT INTO sms_log (school_id, sms_type_id, sms_status_id, phone, message, subject_type, subject_id, created_at, updated_at)
             VALUES (?, (SELECT MIN(id) FROM sms_types), (SELECT MIN(id) FROM sms_statuses), ?, 'Fake receipt for Sample', 'payment', ?, NOW(), NOW())",
            [$this->school['school_id'], $learner['phone'], $paymentId],
        );

        // Someone without the permission can't.
        $this->signIn($this->staff('branch_manager', $this->school['branch_id']));
        $this->assertStatus(403, $this->get($this->base . '/learners/' . $learnerId . '/erase'));

        $this->sessionData = [];
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(200, $this->get($this->base . '/learners/' . $learnerId . '/erase'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/learners/' . $learnerId . '/erase', ['confirm' => 'WRONG', 'reason' => 'Asked by the learner']));
        $this->assertStatus(422, $this->request('POST', $this->base . '/learners/' . $learnerId . '/erase', ['confirm' => $learner['learner_no'], 'reason' => '']));
        self::assertSame('Sample', $this->db->value('SELECT first_name FROM learners WHERE id = ?', [$learnerId]));

        $this->assertStatus(303, $this->request('POST', $this->base . '/learners/' . $learnerId . '/erase', ['confirm' => strtolower($learner['learner_no']), 'reason' => 'Asked by the learner']));
        $after = $this->db->one('SELECT * FROM learners WHERE id = ?', [$learnerId]);
        self::assertSame('Erased', $after['first_name']);
        self::assertSame('', $after['phone']);
        self::assertNull($after['email']);
        self::assertNotNull($after['erased_at']);
        self::assertNotNull($after['deleted_at']);
        self::assertSame($learner['learner_no'], $after['learner_no']);
        $payment = $this->db->one('SELECT * FROM payments WHERE id = ?', [$paymentId]);
        self::assertSame('2500.00', $payment['amount']);
        self::assertSame($receipt, $payment['receipt_no']);
        self::assertNull($payment['note']);
        self::assertSame('[erased]', $this->db->value("SELECT message FROM sms_log WHERE subject_type = 'payment' AND subject_id = ?", [$paymentId]));
        self::assertSame(1, $this->audits('erase', $this->school['school_id']));
        self::assertSame('17500.00', (string) $this->db->value('SELECT balance FROM enrolments WHERE id = ?', [$enrolmentId]));

        // It can't be restored, or erased twice.
        $this->assertStatus(422, $this->request('POST', $this->base . '/learners/' . $learnerId . '/restore'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/learners/' . $learnerId . '/erase', ['confirm' => $learner['learner_no'], 'reason' => 'Again']));
    }

    public function testAnOwnerClosesTheAccountAndItsDataIsErasedAfterTheRetentionPeriod(): void
    {
        $enrolmentId = $this->enrolment();
        $learnerId = (int) $this->db->value('SELECT learner_id FROM enrolments WHERE id = ?', [$enrolmentId]);
        $this->actingAs($this->school['owner_id'])->get(PaymentService::class)->record($enrolmentId, [
            'amount' => '1000', 'payment_method_id' => (string) $this->lookup('payment_methods', 'cash'),
        ]);
        $schoolName = (string) $this->db->value('SELECT name FROM schools WHERE id = ?', [$this->school['school_id']]);

        $this->signIn($this->school['owner_id']);
        self::assertStringContainsString('Close account', $this->get($this->base . '/subscription')->body);
        $this->assertStatus(200, $this->get($this->base . '/subscription/close'));
        $this->assertStatus(422, $this->request('POST', $this->base . '/subscription/close', ['confirm_name' => 'Not the name', 'close_reason' => 'Moving on']));
        $closed = $this->request('POST', $this->base . '/subscription/close', ['confirm_name' => strtoupper($schoolName), 'close_reason' => 'Moving on']);
        $this->assertStatus(303, $closed);
        self::assertSame('/login', $closed->headers['Location']);
        $school = $this->db->one('SELECT s.*, st.code AS status_code FROM schools s JOIN school_statuses st ON st.id = s.school_status_id WHERE s.id = ?', [$this->school['school_id']]);
        self::assertSame('cancelled', $school['status_code']);
        self::assertNotNull($school['closed_at']);
        self::assertSame('Moving on', $school['close_reason']);
        self::assertSame(1, $this->audits('close_account', $this->school['school_id']));
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(403, $this->get($this->base));

        // Platform staff can reopen it while the data is kept; it comes back suspended.
        $platformId = $this->container()->get(PlatformService::class)->createStaff([
            'first_name' => 'Fake', 'last_name' => 'Staff', 'phone' => $this->uniquePhone(), 'password' => self::PASSWORD, 'role' => 'platform_admin', 'temporary' => false,
        ]);
        $this->sessionData = [];
        $this->signIn($platformId);
        $this->assertStatus(303, $this->request('POST', '/platform/schools/' . $this->school['school_id'] . '/reopen-closed', ['why' => 'Owner changed their mind']));
        self::assertSame('suspended', $this->db->value('SELECT st.code FROM schools s JOIN school_statuses st ON st.id = s.school_status_id WHERE s.id = ?', [$this->school['school_id']]));
        self::assertNull($this->db->value('SELECT closed_at FROM schools WHERE id = ?', [$this->school['school_id']]));

        // Closed again; with no retention period set, nothing is erased.
        $this->sessionData = [];
        $this->signIn($this->school['owner_id']);
        $this->assertStatus(303, $this->request('POST', $this->base . '/subscription/close', ['confirm_name' => $schoolName, 'close_reason' => 'Moving on']));
        $this->db->run('UPDATE schools SET closed_at = ? WHERE id = ?', [gmdate('Y-m-d H:i:s', time() - 40 * 86400), $this->school['school_id']]);
        self::assertStringContainsString('not set', $this->container()->get(RetentionJob::class)->run());
        self::assertSame('Sample', $this->db->value('SELECT first_name FROM learners WHERE id = ?', [$learnerId]));

        $this->config(['RETENTION_DAYS_AFTER_CLOSURE' => '30']);
        $summary = $this->container()->get(RetentionJob::class)->run();
        self::assertMatchesRegularExpression('/^\d+ closed schools erased$/', $summary);
        self::assertSame('Erased', $this->db->value('SELECT first_name FROM learners WHERE id = ?', [$learnerId]));
        $owner = $this->db->one('SELECT * FROM users WHERE id = ?', [$this->school['owner_id']]);
        self::assertSame('erased-' . $this->school['owner_id'], $owner['phone']);
        self::assertNull($owner['email']);
        self::assertSame('0', (string) $owner['is_active']);
        self::assertSame('1000.00', (string) $this->db->value('SELECT SUM(p.amount) FROM payments p WHERE p.enrolment_id = ?', [$enrolmentId]));
        self::assertNotNull($this->db->value('SELECT data_erased_at FROM schools WHERE id = ?', [$this->school['school_id']]));
        self::assertSame(1, $this->audits('retention_erase', $this->school['school_id']));

        // Once erased, it can't be reopened.
        $this->sessionData = [];
        $this->signIn($platformId);
        $this->assertStatus(422, $this->request('POST', '/platform/schools/' . $this->school['school_id'] . '/reopen-closed', ['why' => 'Too late']));
    }
}
