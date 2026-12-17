<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Repositories\PlatformRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\UserRepository;
use App\Support\LocalTime;
use App\Support\Phone;
use App\Support\Validator;
use DateTimeImmutable;

/**
 * What platform staff do to a school from the platform portal that is not billing:
 * edit its details, extend a trial, suspend and reopen it, keep support notes, open it
 * read-only as support, and switch maintenance mode. Every change is audited twice:
 * in the school's own log and in the platform log.
 */
final class PlatformService
{
    public const SUPPORT_SESSION_KEY = 'support_school_id';

    public function __construct(
        private readonly SchoolRepository $schools,
        private readonly PlatformRepository $platform,
        private readonly UserRepository $users,
        private readonly LookupRepository $lookups,
        private readonly BillingService $billing,
        private readonly SchoolService $schoolService,
        private readonly AuditService $audit,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly LocalTime $time,
        private readonly Database $db,
    ) {
    }

    /** @return array<string, mixed> */
    public function school(int $schoolId): array
    {
        return $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
    }

    /** The school's public page state for the school page (school's own switch + the platform switch). @return array<string, mixed> */
    public function publicPage(int $schoolId): array
    {
        $this->school($schoolId);
        return $this->platform->publicPageFor($schoolId);
    }

    /** Switches a school's public page on or off from the platform. On never publishes a page the school itself left off. */
    public function setPublicPage(int $schoolId, bool $enabled): void
    {
        $this->auth->require('platform.schools.public_page');
        $this->school($schoolId);
        $this->platform->setPublicPageEnabled($schoolId, $enabled);
        $this->audit->record('public_page', 'school', $schoolId, ['enabled' => $enabled], null);
    }

    /** @param array<string, mixed> $input name, phone, email */
    public function updateSchool(int $schoolId, array $input): void
    {
        $this->auth->require('platform.schools.update');
        $school = $this->school($schoolId);
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'the school name', true, 150),
            'phone' => $v->phone('phone', false),
            'email' => $v->email('email'),
        ];
        $v->throwIfFailed();
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, $values);
        $changes = AuditService::diff(array_intersect_key($school, $values), $values);
        if ($changes !== []) {
            $this->record('update', $schoolId, $changes);
        }
    }

    /**
     * Opens a school for an owner from the platform portal: like public sign-up, but the owner
     * gets a temporary password from staff (changed at first sign-in) and no SMS code.
     *
     * @param array<string, mixed> $input name, slug, phone, email, plan, branch, town, owner_*, password, password_confirmation
     * @return array{school_id: int, slug: string}
     */
    public function createSchool(array $input): array
    {
        $this->auth->require('platform.schools.create');
        $v = new Validator($input);
        $name = $v->text('name', 'the school name', true, 150);
        $slug = strtolower(trim($v->raw('slug')));
        $phone = $v->phone('phone', false);
        $email = $v->email('email');
        $branch = $v->text('branch', 'the first branch name', false, 100);
        $town = $v->text('town', 'a town', false, 100);
        $owner = [
            'first_name' => $v->name('owner_first_name', 'the owner\'s first name'),
            'middle_name' => $v->name('owner_middle_name', 'a middle name', false),
            'last_name' => $v->name('owner_last_name', 'the owner\'s last name'),
            'phone' => $v->raw('owner_phone'),
            'email' => $v->email('owner_email'),
            'password' => $v->raw('owner_password'),
            'temporary' => true,
        ];
        $plan = $v->raw('plan');
        $plans = array_column(array_filter($this->lookups->all('plans'), static fn (array $p): bool => (int) $p['is_active'] === 1), 'code');
        if (!in_array($plan, $plans, true)) {
            $v->error('plan', 'Choose a plan.');
        }
        if ($owner['phone'] === '') {
            $v->error('owner_phone', 'Enter the owner\'s phone.');
        }
        foreach (AuthService::passwordErrors($owner['password'], $v->raw('owner_password_confirmation'), 'owner_password') as $field => $message) {
            $v->error($field, $message);
        }
        $v->throwIfFailed();
        try {
            $created = $this->schoolService->create([
                'name' => (string) $name,
                'slug' => $slug === '' ? SchoolService::slugify((string) $name) : $slug,
                'phone' => $phone,
                'email' => $email,
                'plan' => $plan,
                'branch' => $branch ?? 'Main branch',
                'town' => $town,
                'setup_done' => false,
                'owner' => $owner,
            ]);
        } catch (ValidationException $e) {
            // The address is only typed when the name's own one is taken, so point at the name too.
            throw new ValidationException($e->errors + (isset($e->errors['slug']) && $slug === '' ? ['name' => 'A school with this address exists. Type another web address below.'] : []));
        }
        $this->record('create', $created['school_id'], ['name' => $name, 'plan' => $plan, 'slug' => $created['slug']]);
        return ['school_id' => $created['school_id'], 'slug' => $created['slug']];
    }

    /**
     * Deletes a school, softly: it stops working at once (its people can't sign in, its jobs and
     * SMS stop, it leaves every list), but nothing is erased, so it can be brought back.
     * Staff type the school's name to confirm, and give a reason.
     *
     * @param array<string, mixed> $input confirm_name, delete_reason
     */
    public function deleteSchool(int $schoolId, array $input): void
    {
        $this->auth->require('platform.schools.delete');
        $school = $this->school($schoolId);
        $v = new Validator($input);
        $typed = trim($v->raw('confirm_name'));
        if (mb_strtolower($typed) !== mb_strtolower(trim((string) $school['name']))) {
            $v->error('confirm_name', 'Type the school\'s name exactly as shown to confirm.');
        }
        $reason = $v->text('delete_reason', 'a reason', true, 255);
        $v->throwIfFailed();
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
            'deleted_at' => gmdate('Y-m-d H:i:s'),
            'deleted_by_user_id' => $this->auth->id(),
            'delete_reason' => $reason,
            'school_status_id' => $this->lookups->idFor('school_statuses', 'cancelled'),
        ]);
        $this->record('delete', $schoolId, ['name' => $school['name'], 'status' => $school['status_code'], 'reason' => $reason]);
    }

    /** Brings a deleted school back, suspended, so staff reopen it on purpose. @return string the school name */
    public function restoreSchool(int $schoolId): string
    {
        $this->auth->require('platform.schools.restore');
        $school = $this->schools->findDeletedAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
            'deleted_at' => null,
            'deleted_by_user_id' => null,
            'delete_reason' => null,
            'school_status_id' => $this->lookups->idFor('school_statuses', 'suspended'),
            'suspended_at' => gmdate('Y-m-d H:i:s'),
            'suspension_reason' => 'Brought back after it was deleted. Reopen it when ready.',
            'suspended_by_billing' => 0,
        ]);
        $this->record('restore', $schoolId, ['name' => $school['name']]);
        return (string) $school['name'];
    }

    /** Moves the end of a school's free trial. A school suspended for an unpaid first invoice reopens on trial. @param array<string, mixed> $input trial_ends_on, trial_reason */
    public function extendTrial(int $schoolId, array $input): string
    {
        $this->auth->require('platform.trials.extend');
        $school = $this->school($schoolId);
        $today = $this->time->today();
        $max = (new DateTimeImmutable($today))->modify('+1 year')->format('Y-m-d');
        $v = new Validator($input);
        $ends = $v->date('trial_ends_on', 'the new trial end', true, $today, $max);
        $reason = $v->text('trial_reason', 'a reason', true, 255);
        if (!empty($school['paid_until'])) {
            $v->error('_form', 'This school has paid already, so it has no trial to extend.');
        } elseif ($ends !== null && !empty($school['trial_ends_on']) && $ends <= $school['trial_ends_on']) {
            $v->error('trial_ends_on', 'Pick a day after the current trial end.');
        }
        if (!in_array($school['status_code'], ['trial', 'suspended'], true)) {
            $v->error('_form', 'Only a school on trial, or suspended at the end of its trial, can have its trial extended.');
        }
        $v->throwIfFailed();
        $this->db->transaction(function () use ($schoolId, $school, $ends, $reason): void {
            $this->schools->updateAcrossSchoolsForPlatform($schoolId, ['trial_ends_on' => $ends]);
            // Months the longer trial now covers are free: their unpaid invoices go, or the
            // billing job would suspend the school again over them. The job bills from the new end.
            $voided = $this->billing->voidUncoveredPeriods($schoolId, (string) $ends, 'Trial extended to ' . $ends, $this->auth->id());
            $this->record('extend_trial', $schoolId, ['from' => $school['trial_ends_on'], 'to' => $ends, 'reason' => $reason, 'invoices_voided' => $voided]);
        });
        if ($school['status_code'] === 'suspended' && (int) $school['suspended_by_billing'] === 1) {
            $this->billing->reactivate($schoolId, $this->auth->id(), 'trial extended');
        }
        return (string) $ends;
    }

    public function suspend(int $schoolId, string $reason): void
    {
        $this->auth->require('platform.schools.suspend');
        $school = $this->school($schoolId);
        $reason = trim($reason);
        if ($reason === '') {
            throw new ValidationException(['suspend_reason' => 'Say why the school is suspended. The owner sees it.']);
        }
        if ($school['status_code'] === 'suspended' || $school['status_code'] === 'cancelled') {
            throw new ValidationException(['_form' => 'This school is already ' . $school['status_code'] . '.']);
        }
        $this->billing->suspend($schoolId, mb_substr($reason, 0, 255), false, $this->auth->id());
        $this->audit->record('suspend', 'school', $schoolId, ['reason' => $reason], null);
    }

    public function reactivate(int $schoolId, string $why): void
    {
        $this->auth->require('platform.schools.reactivate');
        $school = $this->school($schoolId);
        $why = trim($why);
        if ($why === '') {
            throw new ValidationException(['why' => 'Say why the school is reopened.']);
        }
        if ($school['status_code'] !== 'suspended') {
            throw new ValidationException(['_form' => 'Only a suspended school can be reopened.']);
        }
        $this->billing->reactivate($schoolId, $this->auth->id(), mb_substr($why, 0, 255));
        $this->audit->record('reactivate', 'school', $schoolId, ['why' => $why], null);
    }

    public function addNote(int $schoolId, string $body): void
    {
        $this->auth->require('platform.support.notes_manage');
        $this->school($schoolId);
        $body = trim($body);
        if ($body === '' || mb_strlen($body) > 2000) {
            throw new ValidationException(['body' => 'Write a note of up to 2,000 characters.']);
        }
        $id = $this->platform->addNote(['school_id' => $schoolId, 'body' => $body, 'created_by_user_id' => $this->auth->id()]);
        $this->audit->record('add_note', 'support_note', $id, null, null);
    }

    /** @return int the school of the note */
    public function deleteNote(int $noteId): int
    {
        $this->auth->require('platform.support.notes_manage');
        $note = $this->platform->note($noteId) ?? throw HttpException::notFound();
        $this->platform->deleteNote($noteId);
        $this->audit->record('delete', 'support_note', $noteId, null, null);
        return (int) $note['school_id'];
    }

    /** Opens the school read-only for support. @return string the school slug */
    public function startSupportView(int $schoolId): string
    {
        $this->auth->require('platform.schools.impersonate');
        $school = $this->school($schoolId);
        $this->session->set(self::SUPPORT_SESSION_KEY, $schoolId);
        $this->record('impersonate_start', $schoolId, null);
        return (string) $school['slug'];
    }

    /** @return int|null the school support was viewing */
    public function endSupportView(): ?int
    {
        $schoolId = $this->session->get(self::SUPPORT_SESSION_KEY);
        if (!is_int($schoolId)) {
            return null;
        }
        $this->session->forget(self::SUPPORT_SESSION_KEY);
        $this->record('impersonate_end', $schoolId, null);
        return $schoolId;
    }

    public function maintenanceOn(): bool
    {
        return is_file($this->maintenanceFile());
    }

    public function setMaintenance(bool $on): void
    {
        $this->auth->require('platform.maintenance.toggle');
        if ($on === $this->maintenanceOn()) {
            return;
        }
        if ($on) {
            file_put_contents($this->maintenanceFile(), gmdate('c') . ' by user ' . $this->auth->id() . "\n");
        } else {
            unlink($this->maintenanceFile());
        }
        $this->audit->record('maintenance', 'system', null, ['on' => $on], null);
    }

    /**
     * Adds a platform staff account (bin/create-platform-user). The role is one of the
     * platform role templates: platform_admin, platform_support or platform_billing.
     *
     * The password is temporary (changed at first sign-in) unless `temporary` is false, as for the demo staff.
     *
     * @param array{first_name: string, middle_name?: string|null, last_name: string, phone: string, email?: string|null, password: string, role: string, temporary?: bool} $data
     */
    public function createStaff(array $data): int
    {
        $errors = [];
        foreach (['first_name' => 'a first name', 'last_name' => 'a last name'] as $field => $label) {
            if (trim($data[$field]) === '') {
                $errors[$field] = "Enter {$label}.";
            }
        }
        $phone = Phone::normalise($data['phone']);
        if ($phone === null) {
            $errors['phone'] = 'Enter a Kenyan mobile number.';
        } elseif ($this->users->phoneTakenAcrossSchools($phone)) {
            $errors['phone'] = 'That phone already has an account.';
        }
        $email = isset($data['email']) && $data['email'] !== '' ? strtolower($data['email']) : null;
        if ($email !== null && (!filter_var($email, FILTER_VALIDATE_EMAIL) || $this->users->emailTakenAcrossSchools($email))) {
            $errors['email'] = 'Enter an email no other account uses.';
        }
        $roleId = $this->platform->platformRoleId($data['role']);
        if ($roleId === null) {
            $errors['role'] = 'Use platform_admin, platform_support or platform_billing.';
        }
        $errors += AuthService::passwordErrors($data['password'], $data['password'], 'password');
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        return $this->platform->createPlatformUser([
            'first_name' => trim($data['first_name']),
            'middle_name' => ($data['middle_name'] ?? '') === '' ? null : trim((string) $data['middle_name']),
            'last_name' => trim($data['last_name']),
            'phone' => $phone,
            'email' => $email,
            'password_hash' => password_hash($data['password'], PASSWORD_DEFAULT),
            'must_change_password' => ($data['temporary'] ?? true) ? 1 : 0,
        ], (int) $roleId);
    }

    private function maintenanceFile(): string
    {
        return dirname(__DIR__, 2) . '/storage/maintenance';
    }

    /**
     * The school's own log shows what support did to it; the platform log shows it too.
     *
     * @param array<string, mixed>|null $details
     */
    private function record(string $action, int $schoolId, ?array $details): void
    {
        $this->audit->record($action, 'school', $schoolId, $details, $schoolId);
        $this->audit->record($action, 'school', $schoolId, $details, null);
    }
}
