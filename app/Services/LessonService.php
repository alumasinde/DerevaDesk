<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\CourseRepository;
use App\Repositories\EnrolmentRepository;
use App\Repositories\InstructorRepository;
use App\Repositories\LessonRepository;
use App\Repositories\LookupRepository;
use App\Repositories\VehicleRepository;
use App\Support\LocalTime;
use App\Support\PersonName;
use App\Support\Validator;

/**
 * Booking, moving and closing lessons. Clash checks on instructor, car and
 * learner, with the school's travel buffer for the instructor and the car.
 * See docs/12-lessons-and-fleet.md.
 */
final class LessonService
{
    public const MIN_MINUTES = 15;
    public const MAX_MINUTES = 240;

    /** Warnings collected by the last book() call, shown after the redirect. @var list<string> */
    private array $bookingWarnings = [];

    public function __construct(
        private readonly Database $db,
        private readonly LessonRepository $lessons,
        private readonly EnrolmentRepository $enrolments,
        private readonly CourseRepository $courses,
        private readonly InstructorRepository $instructors,
        private readonly VehicleRepository $vehicles,
        private readonly LookupRepository $lookups,
        private readonly SettingsService $settings,
        private readonly Auth $auth,
        private readonly AuditService $audit,
        private readonly LocalTime $time,
    ) {
    }

    /** True when the user is the instructor of the lesson. @param array<string, mixed> $lesson */
    public function isOwn(array $lesson): bool
    {
        return $this->auth->id() !== null && (int) $lesson['instructor_user_id'] === $this->auth->id();
    }

    /** True when the user may see the lesson: lessons.view in its branch, or lessons.view_own as its instructor. @param array<string, mixed> $lesson */
    public function canView(array $lesson): bool
    {
        return $this->auth->canInBranch('lessons.view', (int) $lesson['branch_id'])
            || ($this->auth->can('lessons.view_own') && $this->isOwn($lesson));
    }

    /** @return array<string, mixed> */
    public function find(int $id): array
    {
        $lesson = $this->lessons->find($id);
        if ($lesson === null || !$this->canView($lesson)) {
            throw HttpException::notFound();
        }
        return $lesson;
    }

    /** May the user do $action (permission without the _own suffix) on this lesson, counting its _own variant? @param array<string, mixed> $lesson */
    public function may(string $permission, array $lesson): bool
    {
        if ($this->auth->canInBranch($permission, (int) $lesson['branch_id'])) {
            return true;
        }
        $own = match ($permission) {
            'lessons.complete' => 'lessons.complete_own',
            'lessons.update' => 'lessons.note_own',
            default => null,
        };
        return $own !== null && $this->auth->can($own) && $this->isOwn($lesson);
    }

    /** @param array<string, mixed> $lesson */
    private function requireBooked(array $lesson, string $doing): void
    {
        if ($lesson['status_code'] !== 'booked') {
            throw ValidationException::single('_form', "Only a booked lesson can be {$doing}. This one is " . strtolower((string) $lesson['status_name']) . '.');
        }
    }

    /**
     * Book a lesson for an enrolment.
     *
     * @param array<string, mixed> $input enrolment_id, lesson_type_id, instructor_id, vehicle_id, date, start_time, minutes, note, override
     */
    public function book(array $input): int
    {
        $v = new Validator($input);
        $enrolmentId = self::id($v, 'enrolment_id', 'Choose the learner and course.');
        $enrolment = $enrolmentId === null ? null : $this->enrolments->find($enrolmentId);
        if ($enrolmentId !== null && ($enrolment === null || !$this->auth->canInBranch('lessons.book', (int) $enrolment['branch_id']))) {
            $v->error('enrolment_id', 'Choose a learner from the list.');
            $enrolment = null;
        }
        if ($enrolment !== null && $enrolment['status_code'] !== 'active') {
            $v->error('enrolment_id', 'This enrolment is ' . strtolower((string) $enrolment['status_name']) . '. Lessons can only be booked for active enrolments.');
        }
        $typeId = $v->choice('lesson_type_id', 'a lesson type', array_column($this->lookups->options('lesson_types'), 'value'));
        $note = $v->text('note', 'a note', false, 500);
        $this->bookingWarnings = [];
        $slot = $this->cleanSlot($v, $input, $enrolment, $typeId);
        $v->throwIfFailed();
        /** @var array<string, mixed> $enrolment */

        $values = [
            'branch_id' => (int) $enrolment['branch_id'],
            'enrolment_id' => (int) $enrolment['id'],
            'lesson_type_id' => (int) $typeId,
            'lesson_status_id' => $this->lookups->idFor('lesson_statuses', 'booked'),
            'is_extra' => $slot['extra'] ? 1 : 0,
            'note' => $note,
            'booked_by_user_id' => $this->auth->id(),
        ] + $slot['values'];

        return $this->db->transaction(function () use ($values, $slot, $enrolment, $input): int {
            $overridden = $this->checkClashes($slot, (int) $enrolment['learner_id'], null, $input, (int) $enrolment['branch_id']);
            $id = $this->lessons->create($values);
            $this->audit->record('book', 'lesson', $id, [
                'enrolment_id' => $values['enrolment_id'], 'instructor_id' => $values['instructor_id'],
                'vehicle_id' => $values['vehicle_id'], 'starts_at' => $values['starts_at'],
            ]);
            if ($overridden !== []) {
                $this->audit->record('override_clash', 'lesson', $id, ['clashes' => $overridden]);
            }
            if ($slot['pdl_override'] !== null) {
                $this->audit->record('override_pdl', 'lesson', $id, ['reason' => $slot['pdl_override']]);
            }
            return $id;
        });
    }

    /**
     * Move a booked lesson: new time, length, instructor or car. Same checks as booking.
     *
     * @param array<string, mixed> $input date, start_time, minutes, instructor_id, vehicle_id, override
     */
    public function reschedule(int $id, array $input): void
    {
        $lesson = $this->find($id);
        $this->auth->requireInBranch('lessons.reschedule', (int) $lesson['branch_id']);
        $this->requireBooked($lesson, 'moved');
        $enrolment = $this->enrolments->find((int) $lesson['enrolment_id']) ?? throw HttpException::notFound();
        $v = new Validator($input);
        $slot = $this->cleanSlot($v, $input, $enrolment, (int) $lesson['lesson_type_id']);
        $v->throwIfFailed();

        $this->db->transaction(function () use ($id, $lesson, $slot, $input): void {
            $overridden = $this->checkClashes($slot, (int) $lesson['learner_id'], $id, $input, (int) $lesson['branch_id']);
            $this->lessons->update($id, $slot['values']);
            $this->audit->record('reschedule', 'lesson', $id, AuditService::diff($lesson, $slot['values']));
            if ($overridden !== []) {
                $this->audit->record('override_clash', 'lesson', $id, ['clashes' => $overridden]);
            }
            if ($slot['pdl_override'] !== null) {
                $this->audit->record('override_pdl', 'lesson', $id, ['reason' => $slot['pdl_override']]);
            }
        });
    }

    /**
     * Drag and drop in the diary: a new start (local "Y-m-d H:i") and, when dropped
     * in another column, a new instructor or car. The length stays the same.
     */
    public function move(int $id, string $startsLocal, ?int $instructorId, ?int $vehicleId): void
    {
        $lesson = $this->find($id);
        $minutes = (int) round((strtotime((string) $lesson['ends_at']) - strtotime((string) $lesson['starts_at'])) / 60);
        [$date, $time] = array_pad(explode(' ', str_replace('T', ' ', trim($startsLocal)), 2), 2, '');
        $this->reschedule($id, [
            'date' => $date,
            'start_time' => substr($time, 0, 5),
            'minutes' => (string) $minutes,
            'instructor_id' => (string) ($instructorId ?? $lesson['instructor_id']),
            'vehicle_id' => (string) ($vehicleId ?? $lesson['vehicle_id'] ?? ''),
        ]);
    }

    /**
     * Time, instructor and car, checked against the enrolment's class and branch.
     *
     * @param array<string, mixed> $input
     * @param array<string, mixed>|null $enrolment
     * @return array{values: array<string, mixed>, instructor: array<string, mixed>|null, vehicle: array<string, mixed>|null, minutes: int}
     */
    private function cleanSlot(Validator $v, array $input, ?array $enrolment, ?int $typeId): array
    {
        $date = $v->date('date', 'the date', true, '2000-01-01', '2100-12-31');
        $start = trim((string) ($input['start_time'] ?? ''));
        if ($start === '') {
            $v->error('start_time', 'Enter the start time.');
        } elseif (!preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $start)) {
            $v->error('start_time', 'Enter the start time like 09:30.');
        }
        $minutes = $v->integer('minutes', 'the length in minutes', self::MIN_MINUTES, self::MAX_MINUTES);
        if ($minutes !== null && $minutes % 5 !== 0) {
            $v->error('minutes', 'Use a length in steps of 5 minutes.');
        }

        $type = $typeId === null ? null : $this->lookups->find('lesson_types', $typeId);
        $typeCode = $type === null ? null : (string) $type['code'];
        $needsCar = $type === null || (int) $type['needs_vehicle'] === 1;
        $classId = $enrolment === null ? null : (int) $enrolment['licence_class_id'];
        $branchId = $enrolment === null ? null : (int) $enrolment['branch_id'];

        $instructor = null;
        $instructorId = self::id($v, 'instructor_id', 'Choose an instructor.');
        if ($instructorId !== null) {
            $instructor = $this->instructors->find($instructorId);
            if ($instructor === null || ($branchId !== null && (int) $instructor['branch_id'] !== $branchId)) {
                $v->error('instructor_id', 'Choose an instructor of the learner\'s branch.');
                $instructor = null;
            } elseif ((int) $instructor['is_active'] !== 1) {
                $v->error('instructor_id', PersonName::shortFromRow($instructor) . ' is deactivated and can\'t be booked.');
            } elseif ($classId !== null && !in_array($classId, $this->instructors->classIds($instructorId), true)) {
                $v->error('instructor_id', PersonName::shortFromRow($instructor) . ' does not teach class ' . $enrolment['class_code'] . '.');
            } elseif ($date !== null && $instructor['licence_expires_on'] !== null && $instructor['licence_expires_on'] < $date) {
                $v->error('instructor_id', PersonName::shortFromRow($instructor) . "'s instructor licence expired on " . $this->longDate((string) $instructor['licence_expires_on']) . '.');
            }
        }

        $vehicle = null;
        $vehicleRaw = trim((string) ($input['vehicle_id'] ?? ''));
        if ($vehicleRaw !== '') {
            $vehicle = ctype_digit($vehicleRaw) ? $this->vehicles->find((int) $vehicleRaw) : null;
            if ($vehicle === null || ($branchId !== null && (int) $vehicle['branch_id'] !== $branchId)) {
                $v->error('vehicle_id', 'Choose a car of the learner\'s branch.');
                $vehicle = null;
            } elseif ((int) $vehicle['is_active'] !== 1) {
                $v->error('vehicle_id', $vehicle['plate'] . ' is off the road.');
            } elseif ($classId !== null && (int) $vehicle['licence_class_id'] !== $classId) {
                $v->error('vehicle_id', $vehicle['plate'] . ' is a class ' . $vehicle['class_code'] . ' car; this course is class ' . $enrolment['class_code'] . '.');
            } elseif ($date !== null && $vehicle['insurance_expires_on'] !== null && $vehicle['insurance_expires_on'] < $date) {
                $v->error('vehicle_id', $vehicle['plate'] . "'s insurance expired on " . $this->longDate((string) $vehicle['insurance_expires_on']) . '.');
            } elseif ($date !== null && $vehicle['inspection_expires_on'] !== null && $vehicle['inspection_expires_on'] < $date) {
                $v->error('vehicle_id', $vehicle['plate'] . "'s inspection expired on " . $this->longDate((string) $vehicle['inspection_expires_on']) . '.');
            }
        } elseif ($needsCar && $typeCode !== null) {
            $v->error('vehicle_id', 'Choose a car. This lesson type needs one.');
        }
        if (!$needsCar) {
            $vehicle = null;
        }

        // NTSA rule: lesson types flagged needs_pdl (road lessons and mock
        // tests) need a valid provisional licence. Forcing past the check needs
        // lessons.override_pdl and is audited.
        $pdlOverride = null;
        if ($enrolment !== null && $type !== null && (int) $type['needs_pdl'] === 1 && $date !== null) {
            $name = PersonName::shortFromRow($enrolment);
            $pdl = trim((string) ($enrolment['provisional_licence_no'] ?? ''));
            $pdlError = null;
            if ($pdl === '') {
                $pdlError = "{$name} has no provisional driving licence (PDL) recorded. Record it on the learner before road lessons.";
            } elseif ($enrolment['provisional_expires_on'] !== null && $enrolment['provisional_expires_on'] < $date) {
                $pdlError = "{$name}'s provisional licence expired on " . $this->longDate((string) $enrolment['provisional_expires_on']) . '.';
            }
            if ($pdlError !== null) {
                $override = in_array((string) ($input['override_pdl'] ?? ''), ['1', 'on'], true);
                if ($override && $branchId !== null && $this->auth->canInBranch('lessons.override_pdl', $branchId)) {
                    $pdlOverride = $pdlError;
                } else {
                    $v->error('pdl', $pdlError);
                }
            }
        }

        // Course-plan rules: theory before road (the school's road_before_theory
        // setting says warn or block) and lessons booked past the plan flagged
        // is_extra so the school can bill them.
        $extra = false;
        if ($enrolment !== null && $type !== null) {
            [$extra, $planWarning] = $this->planChecks($v, $enrolment, $type);
            if ($planWarning !== null) {
                $this->bookingWarnings[] = $planWarning;
            }
        }

        $startsAt = ($date !== null && !$v->hasError('start_time')) ? $this->time->toUtc($date . ' ' . $start) : null;
        $endsAt = ($startsAt !== null && $minutes !== null) ? gmdate('Y-m-d H:i:s', strtotime($startsAt . ' UTC') + $minutes * 60) : null;
        return [
            'values' => [
                'instructor_id' => $instructor === null ? null : (int) $instructor['id'],
                'vehicle_id' => $vehicle === null ? null : (int) $vehicle['id'],
                'starts_at' => $startsAt,
                'ends_at' => $endsAt,
            ],
            'instructor' => $instructor,
            'vehicle' => $vehicle,
            'minutes' => (int) $minutes,
            'pdl_override' => $pdlOverride,
            'extra' => $extra,
        ];
    }

    /**
     * The enrolment's plan vs its lessons: theory-before-road (warn or block by
     * the school setting) and the extra-lesson flag.
     *
     * @param array<string, mixed> $enrolment
     * @param array<string, mixed> $type lesson_types row
     * @return array{0: bool, 1: string|null} is_extra, warning for warn mode
     */
    private function planChecks(Validator $v, array $enrolment, array $type): array
    {
        $typeId = (int) $type['id'];
        $plan = $this->courses->planFor((int) $enrolment['course_id']);
        $name = PersonName::shortFromRow($enrolment);

        if ((int) $type['needs_pdl'] === 1 && (int) $type['counts_toward_course'] === 1) {
            $theoryPlanned = 0;
            $theoryDone = 0;
            $done = $this->lessons->countByType((int) $enrolment['id'], [$this->lookups->idFor('lesson_statuses', 'done')]);
            foreach ($plan as $row) {
                if ((int) $row['needs_vehicle'] === 0 && (int) $row['counts_toward_course'] === 1) {
                    $theoryPlanned += (int) $row['lesson_count'];
                    $theoryDone += (int) ($done[(int) $row['lesson_type_id']] ?? 0);
                }
            }
            if ($theoryPlanned > $theoryDone) {
                $message = "{$name} has done {$theoryDone} of {$theoryPlanned} theory lessons. NTSA order is theory first.";
                if ($this->settings->roadBeforeTheory() === 'block') {
                    $v->error('lesson_type_id', $message);
                    return [false, null];
                }
                $warning = $message;
            }
        }

        $planCount = 0;
        foreach ($plan as $row) {
            if ((int) $row['lesson_type_id'] === $typeId) {
                $planCount = (int) $row['lesson_count'];
            }
        }
        $taken = $this->lessons->countByType((int) $enrolment['id'], [
            $this->lookups->idFor('lesson_statuses', 'booked'),
            $this->lookups->idFor('lesson_statuses', 'done'),
            $this->lookups->idFor('lesson_statuses', 'missed'),
        ]);
        if ((int) ($taken[$typeId] ?? 0) >= $planCount) {
            $warning = ($warning ?? null) === null
                ? 'This ' . strtolower((string) $type['name']) . ' lesson is extra, not in the course plan. Bill it separately.'
                : $warning . ' This lesson is extra, not in the course plan.';
            return [true, $warning];
        }
        return [false, $warning ?? null];
    }

    /** Warnings collected by the last book() call, shown after the redirect. @return list<string> */
    public function bookingWarnings(): array
    {
        return $this->bookingWarnings;
    }

    /**
     * Locks the instructor and car, finds clashes and refuses them unless the user
     * may override and ticked "Book anyway". Returns the clashes overridden.
     *
     * @param array{values: array<string, mixed>, instructor: array<string, mixed>|null, vehicle: array<string, mixed>|null, minutes: int} $slot
     * @param array<string, mixed> $input
     * @return list<string>
     */
    private function checkClashes(array $slot, int $learnerId, ?int $exceptId, array $input, int $branchId): array
    {
        $values = $slot['values'];
        $this->instructors->lock((int) $values['instructor_id']);
        if ($values['vehicle_id'] !== null) {
            $this->vehicles->lock((int) $values['vehicle_id']);
        }
        $buffer = $this->settings->lessonBufferMinutes();
        $start = strtotime($values['starts_at'] . ' UTC');
        $end = strtotime($values['ends_at'] . ' UTC');
        $buffered = [gmdate('Y-m-d H:i:s', $start - $buffer * 60), gmdate('Y-m-d H:i:s', $end + $buffer * 60)];
        $rows = $this->lessons->clashes(
            ['instructor_id' => (int) $values['instructor_id'], 'vehicle_id' => $values['vehicle_id'], 'learner_id' => $learnerId],
            $buffered,
            [$values['starts_at'], $values['ends_at']],
            [$this->lookups->idFor('lesson_statuses', 'booked'), $this->lookups->idFor('lesson_statuses', 'done')],
            $exceptId,
        );
        if ($rows === []) {
            return [];
        }
        $messages = [];
        foreach ($rows as $row) {
            $messages[] = $this->describeClash($row, $slot, $learnerId, $start, $end, $buffer);
        }
        $messages = array_values(array_unique(array_filter($messages)));
        $override = in_array((string) ($input['override'] ?? ''), ['1', 'on'], true);
        if ($override && $this->auth->canInBranch('lessons.override_clash', $branchId)) {
            return $messages;
        }
        throw new ValidationException(['clash' => implode(' ', $messages)]);
    }

    /**
     * @param array<string, mixed> $row the existing lesson
     * @param array{values: array<string, mixed>, instructor: array<string, mixed>|null, vehicle: array<string, mixed>|null, minutes: int} $slot
     */
    private function describeClash(array $row, array $slot, int $learnerId, int $start, int $end, int $buffer): string
    {
        $from = $this->time->fromUtc((string) $row['starts_at'], 'H:i');
        $to = $this->time->fromUtc((string) $row['ends_at'], 'H:i');
        $day = $this->time->fromUtc((string) $row['starts_at'], 'Y-m-d') === $this->time->fromUtc(gmdate('Y-m-d H:i:s', $start), 'Y-m-d') ? '' : ' on ' . $this->time->fromUtc((string) $row['starts_at'], 'D j M');
        $exact = strtotime($row['starts_at'] . ' UTC') < $end && strtotime($row['ends_at'] . ' UTC') > $start;
        $bufferNote = (!$exact && $buffer > 0) ? " (with the {$buffer}-minute travel buffer)" : '';
        $learner = PersonName::shortFromRow($row);
        $instructor = PersonName::shortFromRow($row, 'instructor_');
        if ((int) $row['instructor_id'] === (int) $slot['values']['instructor_id']) {
            return "{$instructor} already has a lesson from {$from} to {$to}{$day} with {$learner}{$bufferNote}.";
        }
        if ($slot['values']['vehicle_id'] !== null && (int) $row['vehicle_id'] === (int) $slot['values']['vehicle_id']) {
            return "{$row['plate']} is booked from {$from} to {$to}{$day} with {$instructor}{$bufferNote}.";
        }
        if ((int) $row['learner_id'] === $learnerId && $exact) {
            return "{$learner} already has a lesson from {$from} to {$to}{$day} with {$instructor}.";
        }
        return '';
    }

    /** A required id field: digits only, else the message. */
    private static function id(Validator $v, string $field, string $message): ?int
    {
        $raw = $v->raw($field);
        if ($raw === '' || !ctype_digit($raw) || (int) $raw < 1) {
            $v->error($field, $message);
            return null;
        }
        return (int) $raw;
    }

    private function longDate(string $date): string
    {
        return date('j M Y', (int) strtotime($date));
    }

    /** Mark done, with an optional progress note. A mock test also takes a score out of 100. */
    public function complete(int $id, ?string $note, ?string $score = null): void
    {
        $lesson = $this->find($id);
        if (!$this->may('lessons.complete', $lesson)) {
            throw HttpException::forbidden();
        }
        $this->requireBooked($lesson, 'marked done');
        if (strtotime($lesson['starts_at'] . ' UTC') > time()) {
            throw ValidationException::single('_form', "This lesson hasn't started yet. Mark it done once it has.");
        }
        $values = [
            'lesson_status_id' => $this->lookups->idFor('lesson_statuses', 'done'),
            'completed_at' => gmdate('Y-m-d H:i:s'),
            'completed_by_user_id' => $this->auth->id(),
        ];
        if ($lesson['type_code'] === 'mock_test' && $score !== null && trim($score) !== '') {
            $clean = trim($score);
            if (!ctype_digit($clean) || (int) $clean > 100) {
                throw ValidationException::single('score', 'Enter the score out of 100.');
            }
            $values['score'] = (int) $clean;
        }
        $note = $note === null ? '' : trim(mb_substr($note, 0, 500));
        if ($note !== '') {
            $values['note'] = $note;
        }
        $this->lessons->update($id, $values);
        $this->audit->record('complete', 'lesson', $id, $note !== '' ? ['note' => $note] : null);
    }

    /** A progress note on a lesson (staff with lessons.update, or the instructor with lessons.note_own). */
    public function addNote(int $id, string $note): void
    {
        $lesson = $this->find($id);
        if (!$this->may('lessons.update', $lesson)) {
            throw HttpException::forbidden();
        }
        if ($lesson['status_code'] === 'cancelled') {
            throw ValidationException::single('note', 'This lesson was cancelled.');
        }
        $v = new Validator(['note' => $note]);
        $clean = $v->text('note', 'a note', true, 500);
        $v->throwIfFailed();
        $this->lessons->update($id, ['note' => $clean]);
        $this->audit->record('update', 'lesson', $id, ['note' => [$lesson['note'], $clean]]);
    }

    /** Change the lesson type (staff with lessons.update). */
    public function update(int $id, array $input): void
    {
        $lesson = $this->find($id);
        $this->auth->requireInBranch('lessons.update', (int) $lesson['branch_id']);
        $v = new Validator($input);
        $typeId = $v->choice('lesson_type_id', 'a lesson type', array_column($this->lookups->options('lesson_types'), 'value'));
        $note = $v->text('note', 'a note', false, 500);
        $newType = $typeId === null ? null : $this->lookups->find('lesson_types', $typeId);
        if ($newType !== null && $lesson['vehicle_id'] === null && (int) $newType['needs_vehicle'] === 1) {
            $v->error('lesson_type_id', 'Move the lesson to a car first; this lesson type needs one.');
        }
        $v->throwIfFailed();
        $values = ['lesson_type_id' => $typeId, 'note' => $note];
        $this->lessons->update($id, $values);
        $this->audit->record('update', 'lesson', $id, AuditService::diff($lesson, $values));
    }

    public function markMissed(int $id): void
    {
        $lesson = $this->find($id);
        $this->auth->requireInBranch('lessons.mark_missed', (int) $lesson['branch_id']);
        $this->requireBooked($lesson, 'marked missed');
        $this->lessons->update($id, ['lesson_status_id' => $this->lookups->idFor('lesson_statuses', 'missed')]);
        $this->audit->record('mark_missed', 'lesson', $id);
    }

    public function cancel(int $id): void
    {
        $lesson = $this->find($id);
        $this->auth->requireInBranch('lessons.cancel', (int) $lesson['branch_id']);
        $this->requireBooked($lesson, 'cancelled');
        $this->lessons->update($id, ['lesson_status_id' => $this->lookups->idFor('lesson_statuses', 'cancelled')]);
        $this->audit->record('cancel', 'lesson', $id);
    }

    /**
     * Lessons done and left, and the next booked lesson, for an enrolment.
     *
     * @param array<string, mixed> $enrolment from EnrolmentRepository (needs id and course lessons)
     * @return array{done: int, left: int|null, next: array<string, mixed>|null}
     */
    public function progress(array $enrolment, int $courseLessons): array
    {
        $enrolmentId = (int) $enrolment['id'];
        $doneId = $this->lookups->idFor('lesson_statuses', 'done');
        $done = $this->lessons->countWithStatus($enrolmentId, $doneId);
        $missed = $this->lessons->countWithStatus($enrolmentId, $this->lookups->idFor('lesson_statuses', 'missed'));
        $held = $done + $missed;

        // Per-type progress against the course plan: "Theory 4/6, Yard 0/8, Road 2/16".
        $doneByType = $this->lessons->countByType($enrolmentId, [$doneId]);
        $byType = [];
        $planned = 0;
        $countedDone = 0;
        foreach ($this->courses->planFor((int) $enrolment['course_id']) as $row) {
            $typeDone = (int) ($doneByType[(int) $row['lesson_type_id']] ?? 0);
            $byType[] = [
                'code' => $row['type_code'],
                'name' => $row['type_name'],
                'planned' => (int) $row['lesson_count'],
                'done' => $typeDone,
                'counts' => (int) $row['counts_toward_course'] === 1,
            ];
            if ((int) $row['counts_toward_course'] === 1) {
                $planned += (int) $row['lesson_count'];
                $countedDone += min($typeDone, (int) $row['lesson_count']);
            }
        }
        $mocks = array_values(array_filter(
            $this->lessons->forEnrolment($enrolmentId, 50),
            static fn (array $l): bool => $l['type_code'] === 'mock_test' && $l['status_code'] === 'done',
        ));

        return [
            'done' => $done,
            'missed' => $missed,
            'attendance' => $held > 0 ? (int) round(100 * $done / $held) : null,
            'left' => $courseLessons > 0 ? max(0, $courseLessons - $done) : null,
            'byType' => $byType,
            'mocks' => $mocks,
            'suggest_mock' => $planned > 0 && $countedDone >= $planned,
            'next' => $this->lessons->nextBooked($enrolmentId, $this->lookups->idFor('lesson_statuses', 'booked'), gmdate('Y-m-d H:i:s')),
        ];
    }
}
