<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\CounterRepository;
use App\Repositories\ErasureRepository;
use App\Repositories\LearnerRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SettingRepository;
use App\Support\LocalTime;
use App\Support\Validator;

/** Learners and their learner numbers. Branch scope comes from the user's permissions. */
final class LearnerService
{
    public function __construct(
        private readonly Database $db,
        private readonly LearnerRepository $learners,
        private readonly BranchRepository $branches,
        private readonly CounterRepository $counters,
        private readonly SettingRepository $settings,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly LocalTime $time,
        private readonly ErasureRepository $erasure,
        private readonly TenantContext $tenant,
    ) {
    }

    /** Finds a learner the user may act on with $permission in the learner's branch. @return array<string, mixed> */
    public function find(int $id, string $permission = 'learners.view', bool $withDeleted = false): array
    {
        $learner = $this->learners->find($id, $withDeleted);
        if ($learner === null || !$this->auth->canInBranch('learners.view', (int) $learner['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch($permission, (int) $learner['branch_id']);
        return $learner;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function clean(array $input, string $permission): array
    {
        $v = new Validator($input);
        $scope = $this->auth->branchScope($permission);
        $branchIds = array_column($this->branches->options($scope), 'value');
        $today = $this->time->today();
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'first_name' => $v->name('first_name', 'a first name'),
            'middle_name' => $v->name('middle_name', 'a middle name', false),
            'last_name' => $v->name('last_name', 'a last name'),
            'gender_id' => $v->choice('gender_id', 'a gender', array_column($this->lookups->options('genders'), 'value'), false),
            'phone' => $v->phone('phone'),
            'email' => $v->email('email'),
            'id_document_type_id' => $v->choice('id_document_type_id', 'an ID type', array_column($this->lookups->options('id_document_types'), 'value'), false),
            'id_number' => $v->text('id_number', 'an ID number', false, 30),
            'date_of_birth' => $v->date('date_of_birth', 'the date of birth', false, '1920-01-01', $today),
            'provisional_licence_no' => $v->text('provisional_licence_no', 'a provisional licence number', false, 30),
            'provisional_expires_on' => $v->date('provisional_expires_on', 'the provisional licence expiry', false),
            'address' => $v->text('address', 'a home address or estate', false, 160),
            'notes' => $v->text('notes', 'notes about the learner', false, 2000),
            'next_of_kin_name' => $v->text('next_of_kin_name', "the next of kin's name", false, 120),
            'next_of_kin_phone' => $v->phone('next_of_kin_phone', false),
            'next_of_kin_relationship_id' => $v->choice('next_of_kin_relationship_id', 'who they are to the learner', array_column($this->lookups->options('next_of_kin_relationships'), 'value'), false),
        ];
        $this->cleanGuardian($v, $values, $today);
        $this->cleanNextOfKin($v, $values);
        if ($values['id_number'] !== null && $values['id_document_type_id'] === null) {
            $v->error('id_document_type_id', 'Choose the ID type for this number.');
        }
        if ($values['id_number'] !== null && !preg_match('/^[A-Za-z0-9\/-]+$/', $values['id_number'])) {
            $v->error('id_number', 'ID numbers can only have letters, digits, / and -.');
        }
        $v->throwIfFailed();
        if ($values['id_number'] !== null) {
            $values['id_number'] = strtoupper($values['id_number']);
        }
        return $values;
    }

    /** Age 18 is when a learner no longer needs a parent's or guardian's consent (Data Protection Act, 2019, s.33). */
    public const ADULT_AGE = 18;

    /** Whether a date of birth makes the learner under 18 today. False when it is not known. */
    public static function isMinor(?string $dateOfBirth, string $today): bool
    {
        if ($dateOfBirth === null || $dateOfBirth === '') {
            return false;
        }
        $adultOn = (new \DateTimeImmutable($dateOfBirth))->modify('+' . self::ADULT_AGE . ' years')->format('Y-m-d');
        return $adultOn > $today;
    }

    /**
     * A learner under 18 needs a parent or guardian on record and their consent; an adult keeps none.
     * When the date of birth is not given, guardian details may be kept but are not required.
     *
     * @param array<string, mixed> $values filled in place
     */
    private function cleanGuardian(Validator $v, array &$values, string $today): void
    {
        $minor = self::isMinor($values['date_of_birth'], $today);
        $values += [
            'guardian_first_name' => $v->name('guardian_first_name', "the parent's or guardian's first name", $minor),
            'guardian_middle_name' => $v->name('guardian_middle_name', "the parent's or guardian's middle name", false),
            'guardian_last_name' => $v->name('guardian_last_name', "the parent's or guardian's last name", $minor),
            'guardian_phone' => $v->phone('guardian_phone', $minor),
            'guardian_relationship_id' => $v->choice('guardian_relationship_id', 'who they are to the learner', array_column($this->lookups->options('guardian_relationships'), 'value'), $minor),
        ];
        $consent = $v->boolean('guardian_consent');
        if ($minor && !$consent) {
            $v->error('guardian_consent', 'This learner is under 18. Tick the box once their parent or guardian has agreed.');
        }
        if (!$minor && $values['date_of_birth'] !== null) {
            // An adult: guardian details are not needed, so none are kept.
            foreach (['guardian_first_name', 'guardian_middle_name', 'guardian_last_name', 'guardian_phone', 'guardian_relationship_id'] as $key) {
                $values[$key] = null;
            }
            $consent = false;
        }
        $values['guardian_consent'] = $consent && $values['guardian_first_name'] !== null;
    }

    /**
     * A next of kin is the person the school calls in an emergency, for learners of any age.
     * Once a school starts filling it in, a name and a phone are both needed to be useful.
     *
     * @param array<string, mixed> $values filled in place
     */
    private function cleanNextOfKin(Validator $v, array &$values): void
    {
        $any = $values['next_of_kin_name'] !== null || $values['next_of_kin_phone'] !== null || $values['next_of_kin_relationship_id'] !== null;
        if (!$any) {
            return;
        }
        if ($values['next_of_kin_name'] === null) {
            $v->error('next_of_kin_name', "Enter the next of kin's name, or clear these fields.");
        }
        if ($values['next_of_kin_phone'] === null) {
            $v->error('next_of_kin_phone', "Enter the next of kin's phone, or clear these fields.");
        }
    }

    /**
     * Sets when consent was recorded: kept from before while it still stands, now when first given.
     *
     * @param array<string, mixed> $values
     * @param array<string, mixed>|null $before
     * @return array<string, mixed>
     */
    private function withConsent(array $values, ?array $before): array
    {
        $given = (bool) $values['guardian_consent'];
        unset($values['guardian_consent']);
        if (!$given) {
            return $values + ['guardian_consent_at' => null, 'guardian_consent_by_user_id' => null];
        }
        if ($before !== null && $before['guardian_consent_at'] !== null) {
            return $values;
        }
        return $values + ['guardian_consent_at' => $this->db->now(), 'guardian_consent_by_user_id' => $this->auth->id()];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, duplicates: list<array<string, mixed>>}
     */
    public function create(array $input): array
    {
        $values = $this->withConsent($this->clean($input, 'learners.create'), null);
        $duplicates = $this->learners->possibleDuplicates((string) $values['phone'], $values['id_number']);
        $id = $this->db->transaction(function () use ($values): int {
            $prefix = $this->settings->all()['learner_no_prefix'] ?? 'L';
            $number = $prefix . str_pad((string) $this->counters->next('learner_no'), 5, '0', STR_PAD_LEFT);
            $id = $this->learners->create($values + ['learner_no' => $number, 'created_by_user_id' => $this->auth->id()]);
            $this->audit->record('create', 'learner', $id, ['learner_no' => $number]);
            return $id;
        });
        return ['id' => $id, 'duplicates' => $duplicates];
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $learner = $this->find($id, 'learners.update');
        if (!$this->auth->can('learners.view_id_number')) {
            // Users who can't see ID numbers keep the stored ones.
            $input['id_number'] = $learner['id_number'];
            $input['id_document_type_id'] = (string) $learner['id_document_type_id'];
            // The date of birth sits with the ID details on the form, so it is kept too.
            $input['date_of_birth'] = (string) $learner['date_of_birth'];
        }
        $values = $this->withConsent($this->clean($input, 'learners.update'), $learner);
        if ((int) $values['branch_id'] !== (int) $learner['branch_id']) {
            $this->auth->require('enrolments.transfer_branch');
        }
        $this->learners->update($id, $values);
        $diff = AuditService::diff($learner, $values);
        unset($diff['id_number']);
        $this->audit->record('update', 'learner', $id, $diff);
    }

    public function delete(int $id): void
    {
        $this->find($id, 'learners.delete');
        $this->learners->softDelete($id);
        $this->audit->record('delete', 'learner', $id);
    }

    public function restore(int $id): void
    {
        $learner = $this->find($id, 'learners.restore', true);
        if ($learner['erased_at'] !== null) {
            throw ValidationException::single('id', "This learner's details were erased, so they can't be restored.");
        }
        $this->learners->restore($id);
        $this->audit->record('restore', 'learner', $id);
    }

    /**
     * Erases a learner's personal details for good, on a request under the Data Protection Act
     * (s.40). Payments, receipts and the learner number stay so the books still add up. The user
     * types the learner number to confirm, and gives a reason that goes in the audit log.
     *
     * @param array<string, mixed> $input
     */
    public function erase(int $id, array $input): void
    {
        $learner = $this->find($id, 'learners.erase', true);
        if ($learner['erased_at'] !== null) {
            throw ValidationException::single('confirm', "This learner's details were already erased.");
        }
        $v = new Validator($input);
        $typed = strtoupper(trim((string) ($input['confirm'] ?? '')));
        if ($typed !== strtoupper((string) $learner['learner_no'])) {
            $v->error('confirm', 'Type the learner number ' . $learner['learner_no'] . ' to confirm.');
        }
        $reason = $v->text('reason', 'the reason', true, 255);
        $v->throwIfFailed();
        $this->db->transaction(function () use ($id, $reason): void {
            $this->erasure->eraseLearnerForSchool($this->tenant->schoolId(), $id, $this->auth->id(), (string) $reason, $this->db->now());
            $this->audit->record('erase', 'learner', $id, ['reason' => $reason]);
        });
    }
}
