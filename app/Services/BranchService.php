<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\BranchRepository;
use App\Support\Validator;

final class BranchService
{
    public function __construct(
        private readonly BranchRepository $branches,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id, string $permission = 'branches.view', bool $withDeleted = false): array
    {
        $branch = $this->branches->find($id, $withDeleted);
        if ($branch === null || !$this->auth->canInBranch($permission, $id)) {
            throw HttpException::notFound();
        }
        return $branch;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function clean(array $input): array
    {
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'a branch name', true, 100),
            'town' => $v->text('town', 'a town', false, 100),
            'phone' => $v->phone('phone', false),
            'is_active' => $v->boolean('is_active') ? 1 : 0,
        ];
        $v->throwIfFailed();
        return $values;
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        $values = $this->clean($input + ['is_active' => '1']);
        $id = $this->branches->create($values);
        $this->audit->record('create', 'branch', $id, ['name' => $values['name']]);
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $branch = $this->find($id, 'branches.update');
        $values = $this->clean($input);
        $this->branches->update($id, $values);
        $this->audit->record('update', 'branch', $id, AuditService::diff($branch, $values));
    }

    public function delete(int $id): void
    {
        $this->find($id, 'branches.delete');
        if ($this->branches->countLive() <= 1) {
            throw new ValidationException(['_form' => 'A school needs at least one branch.']);
        }
        if ($this->branches->hasActiveLearners($id)) {
            throw new ValidationException(['_form' => 'This branch still has active enrolments. Finish or move them first.']);
        }
        $this->branches->softDelete($id);
        $this->audit->record('delete', 'branch', $id);
    }

    public function restore(int $id): void
    {
        $this->find($id, 'branches.restore', true);
        $this->branches->restore($id);
        $this->audit->record('restore', 'branch', $id);
    }
}
