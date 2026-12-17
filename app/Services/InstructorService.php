<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LessonRepository;
use App\Repositories\LookupRepository;
use App\Support\Validator;

/** Instructors: a staff member with an NTSA instructor licence and the classes they teach. */
final class InstructorService
{
    public function __construct(
        private readonly Database $db,
        private readonly InstructorRepository $instructors,
        private readonly LessonRepository $lessons,
        private readonly BranchRepository $branches,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly ComplianceService $compliance,
    ) {
    }

    /** Finds an instructor the user may act on with $permission in their branch. @return array<string, mixed> */
    public function find(int $id, string $permission = 'instructors.view', bool $withDeleted = false): array
    {
        $instructor = $this->instructors->find($id, $withDeleted);
        if ($instructor === null || !$this->auth->canInBranch('instructors.view', (int) $instructor['branch_id'])) {
            throw HttpException::notFound();
        }
        $this->auth->requireInBranch($permission, (int) $instructor['branch_id']);
        return $instructor;
    }

    /**
     * @param array<string, mixed> $input
     * @return array{0: array<string, mixed>, 1: list<int>} values and class ids
     */
    private function clean(array $input, string $permission, ?array $current): array
    {
        $v = new Validator($input);
        $branchIds = array_column($this->branches->options($this->auth->branchScope($permission)), 'value');
        $values = [
            'branch_id' => $v->choice('branch_id', 'a branch', $branchIds),
            'licence_no' => $v->text('licence_no', 'the instructor licence number', false, 50),
            'licence_expires_on' => $v->date('licence_expires_on', 'the licence expiry', false, '2000-01-01', '2100-12-31'),
            'kcse_grade' => $v->text('kcse_grade', 'the KCSE grade', false, 10),
            'experience_years' => $v->integer('experience_years', 'the years of driving experience', 0, 70, false),
            'ntsa_training_no' => $v->text('ntsa_training_no', 'the NTSA training certificate number', false, 50),
            'dci_clearance_expires_on' => $v->date('dci_clearance_expires_on', 'the DCI clearance expiry', false, '2000-01-01', '2100-12-31'),
            'medical_fitness_expires_on' => $v->date('medical_fitness_expires_on', 'the medical fitness expiry', false, '2000-01-01', '2100-12-31'),
        ];
        if ($current === null) {
            $userId = $v->choice('user_id', 'a staff member', array_column($this->instructors->staffOptions(), 'value'));
            if ($userId !== null && $this->instructors->userTaken($userId)) {
                $v->error('user_id', 'This person is already an instructor.');
            }
            $values['user_id'] = $userId;
        }
        if ($values['licence_no'] !== null) {
            $values['licence_no'] = strtoupper($values['licence_no']);
        }
        $allowed = array_column($this->lookups->options('licence_classes'), 'value');
        $raw = $input['licence_class_ids'] ?? [];
        $classIds = [];
        foreach (is_array($raw) ? $raw : [] as $id) {
            if (!ctype_digit((string) $id) || !in_array((int) $id, $allowed, true)) {
                $v->error('licence_class_ids', 'Choose classes from the list.');
                break;
            }
            $classIds[] = (int) $id;
        }
        if ($classIds === [] && !$v->hasError('licence_class_ids')) {
            $v->error('licence_class_ids', 'Tick at least one class this instructor teaches.');
        }
        $v->throwIfFailed();
        return [$values, array_values(array_unique($classIds))];
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        [$values, $classIds] = $this->clean($input, 'instructors.create', null);
        $this->auth->requireInBranch('instructors.create', $values['branch_id']);
        $id = $this->db->transaction(function () use ($values, $classIds): int {
            $id = $this->instructors->create($values + ['is_active' => 1]);
            $this->instructors->setClasses($id, $classIds);
            $this->audit->record('create', 'instructor', $id, ['user_id' => $values['user_id'], 'licence_no' => $values['licence_no'], 'classes' => $classIds]);
            return $id;
        });
        $this->compliance->sync();
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $instructor = $this->find($id, 'instructors.update');
        [$values, $classIds] = $this->clean($input, 'instructors.update', $instructor);
        $this->db->transaction(function () use ($id, $instructor, $values, $classIds): void {
            $before = $this->instructors->classIds($id);
            $this->instructors->update($id, $values);
            $this->instructors->setClasses($id, $classIds);
            $changes = AuditService::diff($instructor, $values);
            sort($before);
            $sorted = $classIds;
            sort($sorted);
            if ($before !== $sorted) {
                $changes['classes'] = [$before, $sorted];
            }
            $this->audit->record('update', 'instructor', $id, $changes);
        });
        $this->compliance->sync();
    }

    public function setActive(int $id, bool $active): void
    {
        $this->find($id, 'instructors.deactivate');
        $this->instructors->update($id, ['is_active' => $active ? 1 : 0]);
        $this->audit->record('update', 'instructor', $id, ['is_active' => [$active ? 0 : 1, $active ? 1 : 0]]);
        $this->compliance->sync();
    }

    public function delete(int $id): void
    {
        $this->find($id, 'instructors.delete');
        $booked = $this->lessons->countBookedFrom('instructor_id', $id, $this->lookups->idFor('lesson_statuses', 'booked'), gmdate('Y-m-d H:i:s'));
        if ($booked > 0) {
            throw new ValidationException(['_form' => "This instructor has {$booked} booked " . ($booked === 1 ? 'lesson' : 'lessons') . ' to come. Move or cancel them first.']);
        }
        $this->instructors->softDelete($id);
        $this->audit->record('delete', 'instructor', $id);
        $this->compliance->sync();
    }

    public function restore(int $id): void
    {
        $instructor = $this->find($id, 'instructors.restore', true);
        if ($this->instructors->userTaken((int) $instructor['user_id'], $id)) {
            throw new ValidationException(['_form' => 'This person already has another instructor record.']);
        }
        $this->instructors->restore($id);
        $this->audit->record('restore', 'instructor', $id);
        $this->compliance->sync();
    }
}
