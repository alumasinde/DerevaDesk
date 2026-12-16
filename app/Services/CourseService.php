<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Repositories\CourseRepository;
use App\Repositories\LookupRepository;
use App\Support\Money;
use App\Support\Validator;

/** Courses per licence class, with their prices. */
final class CourseService
{
    public function __construct(
        private readonly CourseRepository $courses,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> */
    public function find(int $id, bool $withDeleted = false): array
    {
        return $this->courses->find($id, $withDeleted) ?? throw HttpException::notFound();
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    private function clean(array $input, bool $withPrice): array
    {
        $v = new Validator($input);
        $classIds = array_column($this->lookups->options('licence_classes'), 'value');
        $values = [
            'licence_class_id' => $v->choice('licence_class_id', 'a licence class', $classIds),
            'name' => $v->text('name', 'a course name', true, 120),
            'lessons' => $v->integer('lessons', 'the number of lessons', 0, 500, false) ?? 0,
            'theory_hours' => $v->integer('theory_hours', 'theory hours', 0, 500, false) ?? 0,
            'is_active' => $v->boolean('is_active') ? 1 : 0,
        ];
        if ($withPrice) {
            $cents = $v->money('price', 'a price', true, 100);
            $values['price'] = $cents === null ? null : Money::toDecimal($cents);
        }
        $v->throwIfFailed();
        return $values;
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        $this->auth->require('courses.set_price');
        $values = $this->clean($input + ['is_active' => '1'], true);
        $id = $this->courses->create($values);
        $this->audit->record('create', 'course', $id, ['name' => $values['name'], 'price' => $values['price']]);
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $course = $this->find($id);
        $values = $this->clean($input, $this->auth->can('courses.set_price'));
        $this->courses->update($id, $values);
        $this->audit->record('update', 'course', $id, AuditService::diff($course, $values));
    }

    public function delete(int $id): void
    {
        $this->find($id);
        $this->courses->softDelete($id);
        $this->audit->record('delete', 'course', $id);
    }

    public function restore(int $id): void
    {
        $this->find($id, true);
        $this->courses->restore($id);
        $this->audit->record('restore', 'course', $id);
    }
}
