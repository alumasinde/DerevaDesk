<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Repositories\BranchRepository;
use App\Repositories\CounterRepository;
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
        ];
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

    /**
     * @param array<string, mixed> $input
     * @return array{id: int, duplicates: list<array<string, mixed>>}
     */
    public function create(array $input): array
    {
        $values = $this->clean($input, 'learners.create');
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
        }
        $values = $this->clean($input, 'learners.update');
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
        $this->find($id, 'learners.restore', true);
        $this->learners->restore($id);
        $this->audit->record('restore', 'learner', $id);
    }
}
