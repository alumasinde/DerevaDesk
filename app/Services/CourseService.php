<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Repositories\CourseRepository;
use App\Repositories\LookupRepository;
use App\Support\Money;
use App\Support\Validator;

/**
 * Courses per licence class, with their prices and lesson plans. A plan is one
 * row per lesson type; courses.lessons caches the counted total.
 * See docs/12-lessons-and-fleet.md#lesson-types-and-course-plans.
 */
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
     * @return array{values: array<string, mixed>, plan: array{rows: array<int, array{count: int, minutes: int|null}>, total: int}|null}
     */
    private function clean(array $input, bool $withPrice): array
    {
        $v = new Validator($input);
        $classIds = array_column($this->lookups->options('licence_classes'), 'value');
        $values = [
            'licence_class_id' => $v->choice('licence_class_id', 'a licence class', $classIds),
            'name' => $v->text('name', 'a course name', true, 120),
            'description' => $v->text('description', 'a course description', false, 500),
            'weeks' => $v->integer('weeks', 'the typical duration', 0, 104, false) ?? 0,
            'is_active' => $v->boolean('is_active') ? 1 : 0,
            'show_online' => $v->boolean('show_online') ? 1 : 0,
        ];
        // Deprecated column, kept for history; only written when a value is sent.
        if (isset($input['theory_hours'])) {
            $values['theory_hours'] = $v->integer('theory_hours', 'theory hours', 0, 500, false) ?? 0;
        }
        if ($withPrice) {
            $cents = $v->money('price', 'a price', true, 100);
            $values['price'] = $cents === null ? null : Money::toDecimal($cents);
            $deposit = $v->money('deposit', 'the online deposit', false, 100);
            $values['deposit'] = $deposit === null ? null : Money::toDecimal($deposit);
            if ($deposit !== null && $cents !== null && $deposit > $cents) {
                $v->error('deposit', 'The deposit is more than the course price.');
            }
        }
        $plan = $this->cleanPlan($v, $input);
        $v->throwIfFailed();
        return ['values' => $values, 'plan' => $plan];
    }

    /**
     * Per-type lesson counts from `plan[typeId][count|minutes]`, or null when no
     * plan was sent (legacy callers post a flat `lessons` instead).
     *
     * @param array<string, mixed> $input
     * @return array{rows: array<int, array{count: int, minutes: int|null}>, total: int}|null
     */
    private function cleanPlan(Validator $v, array $input): ?array
    {
        $raw = $input['plan'] ?? null;
        if (!is_array($raw)) {
            return null;
        }
        $rows = [];
        $total = 0;
        foreach ($raw as $typeId => $fields) {
            if (!ctype_digit((string) $typeId) || !$this->lookups->isActiveId('lesson_types', (int) $typeId)) {
                $v->error('plan', 'The plan has an unknown lesson type.');
                continue;
            }
            $fields = is_array($fields) ? $fields : [];
            $countRaw = trim((string) ($fields['count'] ?? ''));
            if ($countRaw === '' || !ctype_digit($countRaw) || (int) $countRaw > 500) {
                $v->error('plan', 'Lesson counts are whole numbers from 0 to 500.');
                continue;
            }
            $minutes = null;
            $minutesRaw = trim((string) ($fields['minutes'] ?? ''));
            if ($minutesRaw !== '') {
                if (!ctype_digit($minutesRaw) || (int) $minutesRaw < LessonService::MIN_MINUTES || (int) $minutesRaw > LessonService::MAX_MINUTES) {
                    $v->error('plan', 'Minutes per lesson are ' . LessonService::MIN_MINUTES . ' to ' . LessonService::MAX_MINUTES . ', or empty.');
                    continue;
                }
                $minutes = (int) $minutesRaw;
            }
            $count = (int) $countRaw;
            if ($count === 0) {
                continue;
            }
            $type = $this->lookups->find('lesson_types', (int) $typeId);
            if ((int) ($type['counts_toward_course'] ?? 1) === 1) {
                $total += $count;
            }
            $rows[(int) $typeId] = ['count' => $count, 'minutes' => $minutes];
        }
        if (!$v->hasError('plan') && $total === 0) {
            $v->error('plan', 'The plan needs at least one lesson that counts toward the course.');
        }
        return ['rows' => $rows, 'total' => $total];
    }

    /**
     * Plan for callers that did not send one: the flat `lessons` field becomes a
     * practical row (as the migration backfilled), otherwise the class defaults.
     *
     * @param array<string, mixed> $input
     * @return array{rows: array<int, array{count: int, minutes: int|null}>, total: int}
     */
    private function planFallback(array $input, ?int $classId): array
    {
        $raw = trim((string) ($input['lessons'] ?? ''));
        if ($raw !== '' && ctype_digit($raw) && (int) $raw > 0) {
            $count = min(500, (int) $raw);
            return ['rows' => [$this->lookups->idFor('lesson_types', 'practical') => ['count' => $count, 'minutes' => null]], 'total' => $count];
        }
        $rows = [];
        $total = 0;
        if ($classId !== null) {
            foreach ($this->courses->classDefaults($classId) as $typeId => $count) {
                if ($count < 1) {
                    continue;
                }
                $type = $this->lookups->find('lesson_types', (int) $typeId);
                $rows[$typeId] = ['count' => $count, 'minutes' => null];
                if ($type !== null && (int) $type['counts_toward_course'] === 1) {
                    $total += $count;
                }
            }
        }
        return ['rows' => $rows, 'total' => $total];
    }

    /** @param array<string, mixed> $input */
    public function create(array $input): int
    {
        $this->auth->require('courses.set_price');
        ['values' => $values, 'plan' => $plan] = $this->clean($input + ['is_active' => '1', 'show_online' => '1'], true);
        if ($plan === null || !$this->auth->can('courses.manage_lesson_plan')) {
            $plan = $this->planFallback($input, $values['licence_class_id'] === null ? null : (int) $values['licence_class_id']);
        }
        $values['lessons'] = $plan['total'];
        $id = $this->courses->create($values);
        $this->courses->replacePlan($id, $plan['rows']);
        $this->audit->record('create', 'course', $id, ['name' => $values['name'], 'price' => $values['price'], 'lesson_plan' => $plan['rows']]);
        return $id;
    }

    /** @param array<string, mixed> $input */
    public function update(int $id, array $input): void
    {
        $course = $this->find($id);
        ['values' => $values, 'plan' => $plan] = $this->clean($input, $this->auth->can('courses.set_price'));
        $this->courses->update($id, $values);
        $details = AuditService::diff($course, $values);
        if ($plan !== null && $this->auth->can('courses.manage_lesson_plan')) {
            $this->courses->replacePlan($id, $plan['rows']);
            $details['lesson_plan'] = $plan['rows'];
        }
        $this->audit->record('update', 'course', $id, $details);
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
