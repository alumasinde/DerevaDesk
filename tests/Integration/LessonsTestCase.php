<?php

declare(strict_types=1);

namespace Tests\Integration;

use App\Repositories\LookupRepository;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\InstructorService;
use App\Services\LearnerService;
use App\Services\StaffService;
use App\Services\VehicleService;

/** Shared set-up for the lessons and fleet tests: a school with a course, a learner, an instructor and a car. */
abstract class LessonsTestCase extends IntegrationTestCase
{
    private static int $phone = 0;

    /** @var array{school_id: int, branch_id: int, owner_id: int, slug: string, roles: array<string, int>} */
    protected array $school;

    protected string $base;

    protected function setUp(): void
    {
        parent::setUp();
        $this->school = $this->createSchool();
        $this->base = '/s/' . $this->school['slug'] . '/app';
    }

    protected function lookup(string $table, string $code): int
    {
        return $this->container()->get(LookupRepository::class)->idFor($table, $code);
    }

    protected function uniquePhone(): string
    {
        return '0711' . (100000 + (++self::$phone) * 7 + random_int(0, 6));
    }

    /** A staff member with a role template, who has already changed their password. */
    protected function staff(string $role, ?int $branchId, string $first = 'Staff'): int
    {
        $n = (string) random_int(1000, 9999);
        $id = $this->actingAs($this->school['owner_id'])->get(StaffService::class)->create([
            'first_name' => $first, 'last_name' => 'Member' . strtr($n, '0123456789', 'abcdefghij'), 'phone' => $this->uniquePhone(),
            'branch_id' => $branchId === null ? 'all' : (string) $branchId, 'role_id' => (string) $this->school['roles'][$role],
            'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);
        $this->db->run('UPDATE users SET must_change_password = 0 WHERE id = ?', [$id]);
        return $id;
    }

    protected function vehicle(string $plate = 'TST 001A', string $class = 'B2', ?int $branchId = null, array $extra = []): int
    {
        return $this->actingAs($this->school['owner_id'])->get(VehicleService::class)->create($extra + [
            'plate' => $plate, 'branch_id' => (string) ($branchId ?? $this->school['branch_id']),
            'licence_class_id' => (string) $this->lookup('licence_classes', $class),
        ]);
    }

    /** @return array{instructor_id: int, user_id: int} */
    protected function instructor(string $first = 'Teach', array $classes = ['B2'], ?int $branchId = null): array
    {
        $userId = $this->staff('instructor', $branchId ?? $this->school['branch_id'], $first);
        $id = $this->actingAs($this->school['owner_id'])->get(InstructorService::class)->create([
            'user_id' => (string) $userId, 'branch_id' => (string) ($branchId ?? $this->school['branch_id']),
            'licence_no' => 'TEST/' . $userId, 'licence_expires_on' => '2099-12-31',
            'licence_class_ids' => array_map(fn (string $c): string => (string) $this->lookup('licence_classes', $c), $classes),
        ]);
        return ['instructor_id' => $id, 'user_id' => $userId];
    }

    /** An active enrolment on a new course of the class. */
    protected function enrolment(string $class = 'B2', string $first = 'Sample', ?int $branchId = null): int
    {
        $c = $this->actingAs($this->school['owner_id']);
        $courseId = $c->get(CourseService::class)->create([
            'name' => 'Course ' . $class . ' ' . random_int(100, 999), 'licence_class_id' => (string) $this->lookup('licence_classes', $class),
            'lessons' => '20', 'price' => '20000',
        ]);
        $learnerId = $c->get(LearnerService::class)->create([
            'branch_id' => (string) ($branchId ?? $this->school['branch_id']), 'first_name' => $first, 'last_name' => 'Learner',
            'phone' => '0722' . random_int(100000, 999999),
            'provisional_licence_no' => 'PDL/' . random_int(10000, 99999), 'provisional_expires_on' => '2099-12-31',
        ])['id'];
        return $c->get(EnrolmentService::class)->create($learnerId, [
            'course_id' => (string) $courseId, 'starts_on' => '2026-01-05', 'payment_plan_type_id' => (string) $this->lookup('payment_plan_types', 'pay_as_you_go'),
        ]);
    }
}
