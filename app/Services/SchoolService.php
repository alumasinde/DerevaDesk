<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Database;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\LookupRepository;
use App\Repositories\RoleRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\SettingRepository;
use App\Repositories\UserRepository;
use App\Support\Phone;

/**
 * Creates a school with its first branch, its copies of the role templates and
 * an owner. Used by bin/create-school and the demo seed until public sign-up
 * arrives with the platform portal.
 */
final class SchoolService
{
    public function __construct(
        private readonly Database $db,
        private readonly SchoolRepository $schools,
        private readonly BranchRepository $branches,
        private readonly RoleRepository $roles,
        private readonly UserRepository $users,
        private readonly SettingRepository $settings,
        private readonly LookupRepository $lookups,
        private readonly TenantContext $tenant,
    ) {
    }

    public static function slugify(string $name): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', $name), '-'));
        return substr($slug, 0, 50) ?: 'school';
    }

    /**
     * @param array{name: string, slug?: string, phone?: string|null, email?: string|null, plan?: string, branch?: string, town?: string|null,
     *              owner: array{first_name: string, middle_name?: string|null, last_name: string, phone: string, email?: string|null, password: string}} $data
     * @return array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>}
     */
    public function create(array $data): array
    {
        $slug = $data['slug'] ?? self::slugify($data['name']);
        $errors = [];
        if (!preg_match('/^[a-z0-9][a-z0-9-]{1,49}$/', $slug)) {
            $errors['slug'] = 'Use 2 to 50 lowercase letters, digits or hyphens.';
        } elseif ($this->schools->slugTaken($slug)) {
            $errors['slug'] = 'That address is taken.';
        }
        $ownerPhone = Phone::normalise($data['owner']['phone']);
        if ($ownerPhone === null) {
            $errors['owner_phone'] = 'Enter a Kenyan mobile number.';
        } elseif ($this->users->phoneTakenAcrossSchools($ownerPhone)) {
            $errors['owner_phone'] = 'That phone already has an account.';
        }
        $ownerEmail = isset($data['owner']['email']) && $data['owner']['email'] !== '' ? strtolower($data['owner']['email']) : null;
        if ($ownerEmail !== null && $this->users->emailTakenAcrossSchools($ownerEmail)) {
            $errors['owner_email'] = 'That email already has an account.';
        }
        $errors += AuthService::passwordErrors($data['owner']['password'], $data['owner']['password'], 'owner_password');
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $this->db->transaction(function () use ($data, $slug, $ownerPhone, $ownerEmail): array {
            $schoolId = $this->schools->create([
                'name' => $data['name'],
                'slug' => $slug,
                'plan_id' => $this->lookups->idFor('plans', $data['plan'] ?? 'standard'),
                'school_status_id' => $this->lookups->idFor('school_statuses', 'trial'),
                'trial_ends_on' => gmdate('Y-m-d', strtotime('+30 days')),
                'phone' => isset($data['phone']) ? Phone::normalise($data['phone']) : null,
                'email' => $data['email'] ?? null,
            ]);
            $branchId = $this->branches->createForNewSchool($schoolId, ['name' => $data['branch'] ?? 'Main branch', 'town' => $data['town'] ?? null]);
            $roles = $this->roles->copyTemplatesForNewSchool($schoolId);
            $ownerId = $this->users->createForNewSchool($schoolId, [
                'first_name' => $data['owner']['first_name'],
                'middle_name' => $data['owner']['middle_name'] ?? null,
                'last_name' => $data['owner']['last_name'],
                'phone' => $ownerPhone,
                'email' => $ownerEmail,
                'password_hash' => password_hash($data['owner']['password'], PASSWORD_DEFAULT),
            ]);
            $this->roles->assignForNewSchool($schoolId, $ownerId, $roles['owner']);

            $previous = $this->tenant->has() ? $this->tenant->school() : null;
            $this->tenant->set(['id' => $schoolId, 'slug' => $slug, 'name' => $data['name']]);
            $this->settings->set('learner_no_prefix', 'L');
            $this->settings->set('receipt_footer', null);
            if ($previous !== null) {
                $this->tenant->set($previous);
            }
            return ['school_id' => $schoolId, 'branch_id' => $branchId, 'owner_id' => $ownerId, 'slug' => $slug, 'roles' => $roles];
        });
    }
}
