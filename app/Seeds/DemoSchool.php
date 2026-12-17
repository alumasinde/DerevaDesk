<?php

declare(strict_types=1);

namespace App\Seeds;

use App\Core\Auth;
use App\Core\Container;
use App\Core\TenantContext;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\UserRepository;
use App\Services\BranchService;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\InstructorService;
use App\Services\LessonService;
use App\Services\LearnerService;
use App\Services\PaymentService;
use App\Services\PermissionLoader;
use App\Services\SchoolService;
use App\Services\StaffService;
use App\Services\VehicleService;
use App\Support\LocalTime;

/**
 * A demo school with clearly fake people, for local work and screenshots.
 * Every name is made up, every phone number uses the 0700 000 xxx range and
 * every number plate starts with DEMO.
 * Runs through the real services so the demo data obeys the same rules.
 */
final class DemoSchool
{
    public const SLUG = 'demo-driving-school';
    public const OWNER_PHONE = '0700000001';
    public const PASSWORD = 'demo-password-123';

    public function __construct(private readonly Container $container)
    {
    }

    public function create(): string
    {
        return $this->container->get(\App\Core\Database::class)->transaction(fn (): string => $this->build());
    }

    private function build(): string
    {
        $schools = $this->container->get(SchoolRepository::class);
        if ($schools->slugTaken(self::SLUG)) {
            return 'The demo school is already there.';
        }

        $created = $this->container->get(SchoolService::class)->create([
            'name' => 'Demo Driving School',
            'slug' => self::SLUG,
            'plan' => 'multi_branch',
            'branch' => 'Demo Town',
            'town' => 'Demo Town',
            'owner' => [
                'first_name' => 'Demo', 'middle_name' => null, 'last_name' => 'Owner',
                'phone' => self::OWNER_PHONE, 'email' => 'owner@demo.invalid', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ],
        ]);

        $tenant = $this->container->get(TenantContext::class);
        $school = $schools->findByIdAcrossSchoolsForPlatform($created['school_id']) ?? [];
        $tenant->set($school);
        $owner = $this->container->get(UserRepository::class)->findForSessionAcrossSchools($created['owner_id']) ?? [];
        $this->container->get(Auth::class)->login($owner, $this->container->get(PermissionLoader::class)->forUser($owner));

        $lookups = $this->container->get(LookupRepository::class);
        $secondBranch = $this->container->get(BranchService::class)->create(['name' => 'Sample Junction', 'town' => 'Sample Junction', 'phone' => '0700000002']);

        $this->container->get(StaffService::class)->create([
            'first_name' => 'Test', 'last_name' => 'Clerk', 'phone' => '0700000003', 'email' => 'clerk@demo.invalid',
            'branch_id' => (string) $secondBranch, 'role_id' => (string) $created['roles']['accounts_clerk'], 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
        ]);

        $courses = $this->container->get(CourseService::class);
        $manual = $courses->create(['licence_class_id' => (string) $lookups->idFor('licence_classes', 'B2'), 'name' => 'Car manual (B2)', 'lessons' => '30', 'theory_hours' => '20', 'price' => '18000']);
        $auto = $courses->create(['licence_class_id' => (string) $lookups->idFor('licence_classes', 'B1'), 'name' => 'Car automatic (B1)', 'lessons' => '25', 'theory_hours' => '20', 'price' => '16500']);
        $bike = $courses->create(['licence_class_id' => (string) $lookups->idFor('licence_classes', 'A2'), 'name' => 'Motorcycle (A2)', 'lessons' => '15', 'theory_hours' => '10', 'price' => '7500']);

        $people = [
            ['Sample', 'Learner', 'One', 'female', $created['branch_id'], $manual, 'instalments', ['6000', '4000']],
            ['Test', null, 'Learner', 'male', $created['branch_id'], $auto, 'full', ['16500']],
            ['Example', 'K.', 'Student', 'female', $secondBranch, $bike, 'pay_as_you_go', ['2500']],
            ['Fake', null, 'Person', 'male', $secondBranch, $manual, 'instalments', []],
        ];
        $learners = $this->container->get(LearnerService::class);
        $enrolments = $this->container->get(EnrolmentService::class);
        $payments = $this->container->get(PaymentService::class);
        $enrolled = [];
        foreach ($people as $i => [$first, $middle, $last, $gender, $branchId, $courseId, $plan, $paid]) {
            $learner = $learners->create([
                'branch_id' => (string) $branchId, 'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                'gender_id' => (string) $lookups->idFor('genders', $gender), 'phone' => sprintf('07000001%02d', $i),
                'provisional_licence_no' => sprintf('PDL/DEMO%02d', $i), 'provisional_expires_on' => gmdate('Y-m-d', time() + 365 * 86400),
            ]);
            $enrolmentId = $enrolments->create($learner['id'], [
                'course_id' => (string) $courseId, 'starts_on' => gmdate('Y-m-d'),
                'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', $plan),
                'deposit' => $plan === 'instalments' ? '6000' : '', 'instalment_count' => '3',
            ]);
            foreach ($paid as $amount) {
                $payments->record($enrolmentId, ['amount' => $amount, 'payment_method_id' => (string) $lookups->idFor('payment_methods', 'cash'), 'note' => 'Demo payment']);
            }
            $enrolled[] = $enrolmentId;
        }

        $this->fleet($created, $secondBranch, $enrolled);
        $this->platformStaff();

        return sprintf(
            "Demo school ready at /s/%s/app. Sign in with phone %s, accounts clerk %s or instructor %s, password %s.\n"
            . "Demo platform staff at /platform: admin %s, support %s, billing %s, same password.",
            self::SLUG, self::OWNER_PHONE, '0700000003', '0700000004', self::PASSWORD, '0700000090', '0700000091', '0700000092',
        );
    }

    /** Demo platform staff, one for each platform role template. */
    private function platformStaff(): void
    {
        $platform = $this->container->get(\App\Services\PlatformService::class);
        foreach ([['Demo', 'Admin', '0700000090', 'platform_admin'], ['Demo', 'Support', '0700000091', 'platform_support'], ['Demo', 'Billing', '0700000092', 'platform_billing']] as [$first, $last, $phone, $role]) {
            if ($this->container->get(UserRepository::class)->phoneTakenAcrossSchools(\App\Support\Phone::normalise($phone) ?? $phone)) {
                continue;
            }
            $platform->createStaff([
                'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'email' => strtolower($last) . '@platform.demo.invalid',
                'password' => self::PASSWORD, 'role' => $role, 'temporary' => false,
            ]);
        }
    }

    /**
     * Two instructors, three cars with DEMO plates and a few lessons: done
     * yesterday, today and later this week, so the diary and the instructor
     * view have something to show.
     *
     * @param array{school_id: int, branch_id: int, roles: array<string, int>} $created
     * @param list<int> $enrolled Enrolment ids in the order of the demo people.
     */
    private function fleet(array $created, int $secondBranch, array $enrolled): void
    {
        $lookups = $this->container->get(LookupRepository::class);
        $class = fn (string $code): string => (string) $lookups->idFor('licence_classes', $code);
        $today = $this->container->get(LocalTime::class)->today();
        $nextYear = LocalTime::addDays($today, 365);

        $vehicles = $this->container->get(VehicleService::class);
        $manualCar = $vehicles->create(['plate' => 'DEMO 001', 'branch_id' => (string) $created['branch_id'], 'licence_class_id' => $class('B2'), 'make_model' => 'Demo hatchback (manual)', 'insurance_expires_on' => $nextYear, 'inspection_expires_on' => LocalTime::addDays($today, 20)]);
        $autoCar = $vehicles->create(['plate' => 'DEMO 002', 'branch_id' => (string) $created['branch_id'], 'licence_class_id' => $class('B1'), 'make_model' => 'Demo saloon (automatic)', 'insurance_expires_on' => $nextYear, 'inspection_expires_on' => $nextYear]);
        $branchCar = $vehicles->create(['plate' => 'DEMO 004', 'branch_id' => (string) $secondBranch, 'licence_class_id' => $class('B2'), 'make_model' => 'Demo hatchback (manual)', 'insurance_expires_on' => LocalTime::addDays($today, 25), 'inspection_expires_on' => $nextYear]);
        $bike = $vehicles->create(['plate' => 'DEMO 003', 'branch_id' => (string) $secondBranch, 'licence_class_id' => $class('A2'), 'make_model' => 'Demo motorcycle', 'insurance_expires_on' => $nextYear, 'inspection_expires_on' => $nextYear]);

        $staff = $this->container->get(StaffService::class);
        $instructors = $this->container->get(InstructorService::class);
        $teach = function (string $first, string $last, string $phone, int $branchId, array $classes) use ($staff, $instructors, $created, $class, $nextYear): int {
            $userId = $staff->create([
                'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'branch_id' => (string) $branchId,
                'role_id' => (string) $created['roles']['instructor'], 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ]);
            return $instructors->create([
                'user_id' => (string) $userId, 'branch_id' => (string) $branchId, 'licence_no' => 'DEMO/' . $phone,
                'licence_expires_on' => $nextYear, 'licence_class_ids' => array_map($class, $classes),
            ]);
        };
        $first = $teach('Demo', 'Instructor', '0700000004', $created['branch_id'], ['B1', 'B2']);
        $second = $teach('Sample', 'Trainer', '0700000005', $secondBranch, ['A2', 'B2']);

        $lessons = $this->container->get(LessonService::class);
        $practical = (string) $lookups->idFor('lesson_types', 'practical');
        $book = fn (int $enrolmentId, int $instructorId, int $vehicleId, int $dayOffset, string $time): int => $lessons->book([
            'enrolment_id' => (string) $enrolmentId, 'lesson_type_id' => $practical,
            'date' => LocalTime::addDays($today, $dayOffset), 'start_time' => $time, 'minutes' => '60',
            'instructor_id' => (string) $instructorId, 'vehicle_id' => (string) $vehicleId,
        ]);

        $done = $book($enrolled[0], $first, $manualCar, -1, '09:00');
        $lessons->complete($done, 'Demo note: good clutch control, practise hill starts.');
        $book($enrolled[0], $first, $manualCar, 0, '09:00');
        $book($enrolled[1], $first, $autoCar, 0, '11:00');
        $book($enrolled[0], $first, $manualCar, 2, '14:00');
        $book($enrolled[2], $second, $bike, 0, '10:00');
        $book($enrolled[3], $second, $branchCar, 1, '15:00');
    }
}
