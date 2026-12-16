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
use App\Services\LearnerService;
use App\Services\PaymentService;
use App\Services\PermissionLoader;
use App\Services\SchoolService;
use App\Services\StaffService;

/**
 * A demo school with clearly fake people, for local work and screenshots.
 * Every name is made up and every phone number uses the 0700 000 xxx range.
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
        foreach ($people as $i => [$first, $middle, $last, $gender, $branchId, $courseId, $plan, $paid]) {
            $learner = $learners->create([
                'branch_id' => (string) $branchId, 'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                'gender_id' => (string) $lookups->idFor('genders', $gender), 'phone' => sprintf('07000001%02d', $i),
            ]);
            $enrolmentId = $enrolments->create($learner['id'], [
                'course_id' => (string) $courseId, 'starts_on' => gmdate('Y-m-d'),
                'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', $plan),
                'deposit' => $plan === 'instalments' ? '6000' : '', 'instalment_count' => '3',
            ]);
            foreach ($paid as $amount) {
                $payments->record($enrolmentId, ['amount' => $amount, 'payment_method_id' => (string) $lookups->idFor('payment_methods', 'cash'), 'note' => 'Demo payment']);
            }
        }

        return sprintf(
            "Demo school ready at /s/%s/app. Sign in with phone %s or accounts clerk %s, password %s.",
            self::SLUG, self::OWNER_PHONE, '0700000003', self::PASSWORD,
        );
    }
}
