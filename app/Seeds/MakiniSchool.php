<?php

declare(strict_types=1);

namespace App\Seeds;

use App\Core\Auth;
use App\Core\Container;
use App\Core\TenantContext;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\UserRepository;
use App\Services\ApplicationService;
use App\Services\BranchService;
use App\Services\CourseService;
use App\Services\EnrolmentService;
use App\Services\InstructorService;
use App\Services\LessonService;
use App\Services\LearnerService;
use App\Services\PaymentService;
use App\Services\PermissionLoader;
use App\Services\PublicPageService;
use App\Services\SchoolService;
use App\Services\StaffService;
use App\Services\VehicleService;
use App\Support\LocalTime;

/**
 * A full demo school, Makini Driving School, for local work and screenshots.
 * Two branches with their own instructors, cars and learners; every person is
 * made up but named like a real Kenyan, and phones sit in the 0712/0733/0722
 * blocks so SMS output (the log provider in dev) looks right.
 * Runs through the real services so the data obeys the same rules as live data.
 */
final class MakiniSchool
{
    public const SLUG = 'makini';
    public const PASSWORD = 'Makini@2024';
    public const ADMIN_PHONE = '0722456701';
    public const ACCOUNTS_PHONE = '0722456702';
    public const MANAGER_PHONE = '0722456703';

    /** Demo schools wiped before seeding, so re-running refreshes the data. */
    private const DEMO_SLUGS = ['demo-driving-school', 'makini'];

    /** @var array<int, list<array{id: int, classes: list<string>}>> branch_id => instructors and the classes they teach */
    private array $instructorsByBranch = [];

    /** @var array<int, list<array{id: int, class: string}>> branch_id => vehicles */
    private array $vehiclesByBranch = [];

    /** @var array<int, string> course key => course id */
    private array $courses = [];

    /** @var array<int, string> course id => licence class code */
    private array $courseClasses = [];

    /** @var array<int, int> course id => price in shillings */
    private array $coursePrices = [];

    private int $mpesaSeq = 1;

    public function __construct(private readonly Container $container)
    {
    }

    public function create(): string
    {
        return $this->container->get(\App\Core\Database::class)->transaction(fn (): string => $this->build());
    }

    private function build(): string
    {
        $this->wipeDemoSchools();

        $schools = $this->container->get(SchoolRepository::class);
        $created = $this->container->get(SchoolService::class)->create([
            'name' => 'Makini Driving School',
            'slug' => self::SLUG,
            'plan' => 'multi_branch',
            'branch' => 'Nairobi CBD',
            'town' => 'Nairobi',
            'phone' => '0711456780',
            'email' => 'info@makinidrivingschool.com',
            'owner' => [
                'first_name' => 'David', 'middle_name' => 'Mwangi', 'last_name' => 'Kamau',
                'phone' => self::ADMIN_PHONE, 'email' => 'admin@makinidrivingschool.com',
                'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ],
        ]);
        $schoolId = (int) $created['school_id'];
        $cbd = (int) $created['branch_id'];

        $tenant = $this->container->get(TenantContext::class);
        $school = $schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? [];
        $tenant->set($school);
        $owner = $this->container->get(UserRepository::class)->findForSessionAcrossSchools($created['owner_id']) ?? [];
        $this->container->get(Auth::class)->login($owner, $this->container->get(PermissionLoader::class)->forUser($owner));

        // School details the create form does not take: licence number for compliance pages,
        // and the main branch shows on the public page (created before the flag existed).
        $schools->updateAcrossSchoolsForPlatform($schoolId, ['ntsa_licence_no' => 'NTSA/DS/0148/2023']);
        $this->container->get(\App\Core\Database::class)->run('UPDATE branches SET show_online = 1 WHERE id = ?', [$cbd]);

        // The demo school already accepted the current terms and privacy versions.
        $legal = $this->container->get(\App\Services\LegalService::class);
        $versions = $legal->versions();
        if (!in_array('draft', $versions, true)) {
            $legal->record($schoolId, (int) $created['owner_id'], $versions['terms'], $versions['privacy'], gmdate('Y-m-d H:i:s'), '127.0.0.1');
        }

        $thika = $this->container->get(BranchService::class)->create(['name' => 'Thika Road', 'town' => 'Thika', 'phone' => '0711456781']);

        $this->staff($created, $cbd, $thika);
        $this->courses($cbd);
        $this->vehicles($cbd, $thika);
        $enrolments = $this->learners($cbd, $thika);
        $this->lessons($enrolments, $cbd, $thika);
        $this->graduates($enrolments);
        $this->publicPage($cbd, $thika);

        $this->platformStaff();

        return sprintf(
            "Makini Driving School ready at /s/%s/app.\n"
            . "  School admin:      %s (admin@makinidrivingschool.com)\n"
            . "  Accounts clerk:    %s (accountant@makinidrivingschool.com)\n"
            . "  Branch manager:    %s (manager@makinidrivingschool.com)\n"
            . "  One instructor:    0733210011 (instructor at Nairobi CBD)\n"
            . "  Password for all:  %s\n"
            . "Demo platform staff at the admin endpoint: admin %s, support %s, billing %s, same demo password.",
            self::SLUG, self::ADMIN_PHONE, self::ACCOUNTS_PHONE, self::MANAGER_PHONE, self::PASSWORD,
            '0700000090', '0700000091', '0700000092',
        );
    }

    /**
     * Hard-deletes earlier demo schools and every row that belongs to them.
     * Tenant tables are discovered from the schema so new migrations are
     * covered automatically; the few school-owned tables without a school_id
     * column are emptied by the ids captured first.
     */
    private function wipeDemoSchools(): void
    {
        $db = $this->container->get(\App\Core\Database::class);
        foreach (self::DEMO_SLUGS as $slug) {
            $row = $db->one('SELECT id FROM schools WHERE slug = ?', [$slug]);
            if ($row === null) {
                continue;
            }
            $id = (int) $row['id'];
            $tenantTables = array_map(
                static fn (array $r): string => (string) $r['TABLE_NAME'],
                $db->all(
                    "SELECT DISTINCT TABLE_NAME FROM information_schema.COLUMNS
                      WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME = 'school_id' AND TABLE_NAME <> 'schools'",
                ),
            );
            $db->run('SET FOREIGN_KEY_CHECKS = 0');
            $db->run('DELETE il FROM invoice_lines il JOIN invoices i ON i.id = il.invoice_id WHERE i.school_id = ?', [$id]);
            $db->run('DELETE bc FROM billing_callbacks bc JOIN invoices i ON i.id = bc.invoice_id WHERE i.school_id = ?', [$id]);
            $db->run('DELETE lc FROM instructor_licence_classes lc JOIN instructors i ON i.id = lc.instructor_id WHERE i.school_id = ?', [$id]);
            $db->run('DELETE rp FROM role_permissions rp JOIN roles r ON r.id = rp.role_id WHERE r.school_id = ?', [$id]);
            foreach ($tenantTables as $table) {
                $db->run("DELETE FROM `{$table}` WHERE school_id = ?", [$id]);
            }
            $db->run('DELETE FROM schools WHERE id = ?', [$id]);
            $db->run('SET FOREIGN_KEY_CHECKS = 1');

            $dir = $this->container->get(\App\Core\Config::class)->basePath() . '/storage/uploads/public/' . $id;
            if (is_dir($dir)) {
                foreach (glob($dir . '/*') ?: [] as $file) {
                    unlink($file);
                }
                rmdir($dir);
            }
        }
    }

    /** Front-office staff: accounts clerk, branch manager, then 12 instructors. @param array{roles: array<string, int>} $created */
    private function staff(array $created, int $cbd, int $thika): void
    {
        $users = $this->container->get(UserRepository::class);
        $staff = $this->container->get(StaffService::class);
        // Demo staff sign straight in: no forced password change.
        foreach ([
            ['Grace', 'Achieng', 'Otieno', self::ACCOUNTS_PHONE, 'accountant@makinidrivingschool.com', $cbd, 'accounts_clerk'],
            ['Peter', 'Njoroge', 'Maina', self::MANAGER_PHONE, 'manager@makinidrivingschool.com', $thika, 'branch_manager'],
        ] as [$first, $middle, $last, $phone, $email, $branchId, $role]) {
            $id = $staff->create([
                'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                'phone' => $phone, 'email' => $email,
                'branch_id' => (string) $branchId, 'role_id' => (string) $created['roles'][$role],
                'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
            ]);
            $users->update($id, ['must_change_password' => 0]);
        }

        $nextYear = LocalTime::addDays($this->container->get(LocalTime::class)->today(), 365);
        $instructors = $this->container->get(InstructorService::class);
        $class = fn (string $code): string => (string) $this->lookups()->idFor('licence_classes', $code);
        $seq = 10;
        foreach ([
            $cbd => [
                ['James', 'Mwangi', 'Githinji', ['B2']],
                ['Mary', 'Wanjiru', 'Njoroge', ['B1', 'B2', 'B3']],
                ['Joseph', 'Otieno', 'Odhiambo', ['B2', 'C1']],
                ['Faith', 'Chebet', 'Kiprop', ['B1']],
                ['Daniel', 'Mutua', 'Kilonzo', ['A2', 'B2']],
                ['Rose', 'Nyambura', 'Gitau', ['B2', 'D1']],
            ],
            $thika => [
                ['Peter', 'Mbugua', 'Njuguna', ['B1', 'B2', 'C1']],
                ['Alice', 'Akinyi', 'Ouma', ['B2']],
                ['Samuel', 'Kiprono', 'Bett', ['B2', 'D1', 'D2']],
                ['Jane', 'Muthoni', 'Karanja', ['B1']],
                ['George', 'Onyango', 'Wekesa', ['B2']],
                ['Lucy', 'Wairimu', 'Ngugi', ['A2', 'B2']],
            ],
        ] as $branchId => $people) {
            foreach ($people as [$first, $middle, $last, $classes]) {
                $seq++;
                $userId = $staff->create([
                    'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                    'phone' => sprintf('0733210%03d', $seq), 'email' => null,
                    'branch_id' => (string) $branchId, 'role_id' => (string) $created['roles']['instructor'],
                    'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD,
                ]);
                $users->update($userId, ['must_change_password' => 0]);
                $this->instructorsByBranch[$branchId][] = [
                    'id' => $instructors->create([
                        'user_id' => (string) $userId, 'branch_id' => (string) $branchId,
                        'licence_no' => sprintf('NTSA/INSTR/%05d', 3200 + $seq),
                        'licence_expires_on' => $nextYear,
                        'licence_class_ids' => array_map($class, $classes),
                    ]),
                    'classes' => $classes,
                ];
            }
        }
    }

    /** Nine courses across the licence classes a Nairobi school actually sells. */
    private function courses(int $cbd): void
    {
        $courses = $this->container->get(CourseService::class);
        $class = fn (string $code): string => (string) $this->lookups()->idFor('licence_classes', $code);
        foreach ([
            'b_manual' => ['B2', 'Class B Driving Course (Manual)', 'The full NTSA course for manual cars: theory, yard, town and highway driving, then the test.', '30', '20', '8', '21500', '8000'],
            'b_auto' => ['B1', 'Class B Driving Course (Automatic)', 'Learn on automatic cars. Same NTSA syllabus as the manual course, without the clutch work.', '25', '20', '7', '19500', '7000'],
            'boda' => ['A2', 'Boda Boda Rider Course', 'For motorcycle taxi and courier riders: riding skills, road safety and the NTSA A2 test.', '15', '10', '4', '9500', '4000'],
            'taxi' => ['B3', 'Taxi and PSV Driver Course', 'For drivers going into taxi and PSV work: passenger handling, routes and the B3 endorsement.', '12', '12', '3', '14000', '5000'],
            'truck' => ['C1', 'Light Truck Driving (C1)', 'Move up to light trucks and pickups over 3.5 tonnes. For drivers with B2 experience.', '20', '15', '6', '26000', '10000'],
            'psv' => ['D1', 'PSV Van and Matatu (D1)', 'For matatu and shuttle drivers: PSV rules, passenger safety and the D1 test.', '18', '15', '6', '24000', '9000'],
            'bus' => ['D2', 'Minibus and Bus (D2)', 'For drivers moving up to 14 to 32-seater buses: vehicle control and the D2 test.', '22', '15', '8', '29000', '10000'],
            'refresher' => ['B2', 'Refresher Driving Course', 'For licensed drivers getting back behind the wheel: eight practical lessons at your pace.', '8', '0', '2', '7500', '3000'],
            'moto' => ['A1', 'Motorcycle Basics (A1)', 'Start on light motorcycles: balance, control, town riding and the NTSA A1 test.', '10', '8', '3', '8000', '3000'],
        ] as $key => [$code, $name, $description, $lessons, $theory, $weeks, $price, $deposit]) {
            $id = $courses->create([
                'licence_class_id' => $class($code), 'name' => $name, 'description' => $description,
                'lessons' => $lessons, 'theory_hours' => $theory, 'weeks' => $weeks,
                'price' => $price, 'deposit' => $deposit,
            ]);
            $this->courses[$key] = $id;
            $this->courseClasses[$id] = $code;
            $this->coursePrices[$id] = (int) $price;
        }
    }

    /** Cars, bikes, a truck and a matatu van with plausible Kenyan plates. */
    private function vehicles(int $cbd, int $thika): void
    {
        $vehicles = $this->container->get(VehicleService::class);
        $today = $this->container->get(LocalTime::class)->today();
        $class = fn (string $code): string => (string) $this->lookups()->idFor('licence_classes', $code);
        foreach ([
            $cbd => [
                ['KDN 421A', 'B2', 'Toyota Vitz (manual)', 365, 40],
                ['KDM 308B', 'B1', 'Toyota Axio (automatic)', 365, 120],
                ['KDC 776C', 'B2', 'Toyota Probox (manual)', 300, 90],
                ['KDL 611P', 'B3', 'Toyota Premio (taxi)', 340, 55],
                ['KMFE 234Y', 'A2', 'Bajaj Boxer 150', 365, 200],
            ],
            $thika => [
                ['KDN 890E', 'B2', 'Toyota Corolla NZE (manual)', 365, 60],
                ['KDM 155F', 'B1', 'Toyota Vitz (automatic)', 330, 12],
                ['KMEG 671Z', 'A2', 'Honda CB 125', 365, 150],
                ['KDK 330H', 'C1', 'Isuzu NKR (light truck)', 365, 75],
                ['KDK 544J', 'D1', 'Toyota Hiace van', 365, 200],
                ['KDL 882L', 'D2', 'Isuzu NQR minibus', 300, 150],
            ],
        ] as $branchId => $fleet) {
            foreach ($fleet as [$plate, $code, $model, $insureDays, $inspectDays]) {
                $this->vehiclesByBranch[$branchId][] = [
                    'id' => $vehicles->create([
                        'plate' => $plate, 'branch_id' => (string) $branchId, 'licence_class_id' => $class($code),
                        'make_model' => $model,
                        'insurance_expires_on' => LocalTime::addDays($today, $insureDays),
                        'inspection_expires_on' => LocalTime::addDays($today, $inspectDays),
                    ]),
                    'class' => $code,
                ];
            }
        }
    }

    /**
     * Fifty-two learners across the two branches, enrolled with a realistic mix
     * of payment plans and payments recorded against them.
     *
     * @return list<array{id: int, branch: int, course: int, key: string, price: int, done: bool}>
     */
    private function learners(int $cbd, int $thika): array
    {
        $learners = $this->container->get(LearnerService::class);
        $enrolments = $this->container->get(EnrolmentService::class);
        $payments = $this->container->get(PaymentService::class);
        $lookups = $this->lookups();
        $nationalId = (string) $lookups->idFor('id_document_types', 'national_id');
        $today = $this->container->get(LocalTime::class)->today();

        $plans = ['instalments', 'full', 'pay_as_you_go'];
        $out = [];
        $seq = 0;
        foreach ([$cbd => [self::CBD_LEARNERS, self::CBD_COURSES], $thika => [self::THIKA_LEARNERS, self::THIKA_COURSES]] as $branchId => [$people, $rotation]) {
            foreach ($people as $i => [$first, $middle, $last, $gender]) {
                $seq++;
                $key = $rotation[$i % count($rotation)];
                $plan = $plans[$seq % 3];
                $learner = $learners->create([
                    'branch_id' => (string) $branchId,
                    'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                    'gender_id' => (string) $lookups->idFor('genders', $gender),
                    'phone' => sprintf('0712%06d', 300000 + $seq + ($branchId === $thika ? 500 : 0)),
                    'id_document_type_id' => $nationalId,
                    'id_number' => (string) (27500000 + $seq * 137),
                    'date_of_birth' => sprintf('%d-%02d-%02d', 1985 + ($seq % 20), 1 + ($seq % 12), 1 + ($seq % 27)),
                    'provisional_licence_no' => sprintf('PDL/NRB/%d/%05d', (int) date('Y'), 4000 + $seq),
                    'provisional_expires_on' => LocalTime::addDays($today, 300 + ($seq % 60)),
                    'address' => ['Kilimani', 'Roysambu', 'Umoja', 'Karen', 'Ruiru', 'Juja', 'Kasarani', 'Embu'][$seq % 8],
                ]);
                $courseId = $this->courses[$key];
                $enrolmentId = $enrolments->create($learner['id'], [
                    'course_id' => (string) $courseId,
                    'starts_on' => LocalTime::addDays($today, -85 + ($seq % 75)),
                    'payment_plan_type_id' => (string) $lookups->idFor('payment_plan_types', $plan),
                    'deposit' => $plan === 'instalments' ? (string) min(8000, intdiv($this->coursePrices[$courseId], 3)) : '',
                    'instalment_count' => '4',
                    'due_day' => '5',
                ]);
                $this->recordPayments($enrolmentId, $courseId, $plan, $seq);
                $out[] = ['id' => $enrolmentId, 'branch' => $branchId, 'course' => $courseId, 'key' => $key, 'price' => $this->coursePrices[$courseId], 'done' => false];
            }
        }
        return $out;
    }

    /** Deposit plus instalments, a full payment, or small pay-as-you-go bits. */
    private function recordPayments(int $enrolmentId, int $courseId, string $plan, int $seq): void
    {
        $payments = $this->container->get(PaymentService::class);
        $price = $this->coursePrices[$courseId];
        $today = $this->container->get(LocalTime::class)->today();
        $pay = function (int $amount, int $daysAgo, string $method) use ($payments, $enrolmentId, $today): void {
            $input = [
                'amount' => (string) $amount,
                'payment_method_id' => (string) $this->lookups()->idFor('payment_methods', $method),
                'paid_at' => LocalTime::addDays($today, -$daysAgo) . ' 11:' . str_pad((string) random_int(10, 59), 2, '0', STR_PAD_LEFT),
                'note' => '',
            ];
            if ($method === 'mpesa_paybill') {
                $input['reference'] = sprintf('MK%08d', $this->mpesaSeq++);
            }
            $payments->record($enrolmentId, $input);
        };

        $method = $seq % 4 === 3 ? 'cash' : 'mpesa_paybill';
        $paid = match ($plan) {
            'full' => [$price],
            'instalments' => $seq % 5 === 0
                ? [min(8000, intdiv($price, 3))]                                    // deposit only, still owing
                : [min(8000, intdiv($price, 3)), min(6000, intdiv($price, 4))],     // deposit + one instalment
            default => [min(3000, intdiv($price, 5)), min(2500, intdiv($price, 6))],
        };
        $days = 60;
        foreach ($paid as $amount) {
            $pay($amount, $days, $method);
            $days -= 15;
        }
    }

    /**
     * Lessons over the last fortnight (done, with notes) and the coming week,
     * so the diary, instructor view and reports have something to show.
     *
     * @param list<array{id: int, branch: int, course: int, key: string}> $enrolments
     */
    private function lessons(array $enrolments, int $cbd, int $thika): void
    {
        $lessons = $this->container->get(LessonService::class);
        $lookups = $this->lookups();
        $today = $this->container->get(LocalTime::class)->today();
        $typeIds = [
            'practical' => (string) $lookups->idFor('lesson_types', 'practical'),
            'theory' => (string) $lookups->idFor('lesson_types', 'theory'),
            'mock_test' => (string) $lookups->idFor('lesson_types', 'mock_test'),
        ];
        $notes = [
            'Confident on the road, keep practising mirror checks.',
            'Good progress with roundabouts, hill starts next lesson.',
            'Parking is coming along, still rushing the clutch release.',
            'Theory solid. Watch following distance on Thika Road.',
            'Much calmer in traffic today, ready for the bypass.',
            'Needs more work on reverse parking before the mock test.',
        ];

        // Whole-hour slots between 07:00 and 17:00, no instructor or car used
        // twice in the same hour: the clash check also adds a travel buffer.
        $busy = [];
        $book = function (array $e, string $instructorId, string $vehicleId, string $typeId, int $dayOffset, int $seed) use ($lessons, $today, &$busy): ?int {
            foreach (range(0, 9) as $k) {
                $date = LocalTime::addDays($today, $dayOffset);
                $hour = 7 + (($seed + $k) % 10);
                // An hour lesson plus the 15-minute travel buffer keeps the
                // instructor and car busy for an hour either side too.
                if (isset($busy['i'][$instructorId][$date][$hour]) || isset($busy['v'][$vehicleId][$date][$hour])) {
                    continue;
                }
                foreach ([$hour - 1, $hour, $hour + 1] as $h) {
                    $busy['i'][$instructorId][$date][$h] = true;
                    $busy['v'][$vehicleId][$date][$h] = true;
                }
                return $lessons->book([
                    'enrolment_id' => (string) $e['id'], 'lesson_type_id' => $typeId,
                    'date' => $date, 'start_time' => sprintf('%02d:00', $hour), 'minutes' => '60',
                    'instructor_id' => $instructorId, 'vehicle_id' => $vehicleId,
                ]);
            }
            return null;
        };

        foreach ($enrolments as $i => $e) {
            if ($i % 3 === 2) {
                continue; // a third have not started lessons yet
            }
            $class = $this->courseClasses[$e['course']] ?? '';
            // A lesson needs an instructor who teaches the course's class; a
            // car lesson also needs a matching car in that branch.
            $instructors = array_values(array_filter(
                $this->instructorsByBranch[$e['branch']] ?? [],
                static fn (array $instructor): bool => in_array($class, $instructor['classes'], true),
            ));
            $vehicles = array_values(array_filter(
                $this->vehiclesByBranch[$e['branch']] ?? [],
                static fn (array $vehicle): bool => $vehicle['class'] === $class,
            ));
            if ($instructors === [] || $vehicles === []) {
                continue;
            }
            $instructor = $instructors[$i % count($instructors)];
            $vehicle = $vehicles[$i % count($vehicles)];
            $past = $i % 4 === 0 ? 3 : 2;
            for ($n = 0; $n < $past; $n++) {
                $type = $n === $past - 1 && $i % 5 === 0 ? 'mock_test' : ($n === 0 && $i % 4 === 0 ? 'theory' : 'practical');
                // Spread lessons over the last fortnight so instructors and cars are not all booked on the same days.
                $id = $book($e, (string) $instructor['id'], (string) $vehicle['id'], $typeIds[$type], -(1 + (($i * 2 + $n * 5) % 14)), $i + $n);
                if ($id !== null) {
                    $lessons->complete($id, $notes[$i % count($notes)], $type === 'mock_test' ? (string) (58 + ($i * 7) % 39) : null);
                }
            }
            // One or two lessons still to come this week.
            foreach ([1, 3] as $ahead) {
                if ($i % 2 === 0 && $ahead === 3) {
                    continue;
                }
                $book($e, (string) $instructor['id'], (string) $vehicle['id'], $typeIds['practical'], $ahead + ($i % 5), $i + $ahead);
            }
        }
    }

    /**
     * A handful of learners already finished: some passed their NTSA test,
     * two failed and wait to resit, one withdrew. Fills the tests page and
     * the graduates list.
     *
     * @param list<array{id: int}> $enrolments
     */
    private function graduates(array $enrolments): void
    {
        $enrolmentService = $this->container->get(EnrolmentService::class);
        $lookups = $this->lookups();
        $today = $this->container->get(LocalTime::class)->today();
        $status = fn (string $code): string => (string) $lookups->idFor('enrolment_statuses', $code);
        $result = fn (string $code): string => (string) $lookups->idFor('test_results', $code);
        $instalments = (string) $lookups->idFor('payment_plan_types', 'instalments');

        $finish = function (int $enrolmentId, string $statusCode, ?string $resultCode, int $testDaysAgo) use ($enrolmentService, $today, $status, $result, $instalments): void {
            $enrolmentService->update($enrolmentId, [
                'starts_on' => LocalTime::addDays($today, -100),
                'enrolment_status_id' => $status($statusCode),
                'test_date' => $resultCode === null ? '' : LocalTime::addDays($today, -$testDaysAgo),
                'test_result_id' => $resultCode === null ? '' : $result($resultCode),
                'payment_plan_type_id' => $instalments, 'deposit' => '5000', 'instalment_count' => '3',
            ]);
        };

        foreach ([6, 13, 21, 30, 38, 45] as $i) {
            if (isset($enrolments[$i])) {
                $finish($enrolments[$i]['id'], 'completed', 'passed', 20 + $i);
            }
        }
        foreach ([10, 33] as $i) {
            if (isset($enrolments[$i])) {
                $finish($enrolments[$i]['id'], 'active', 'failed', 40);
            }
        }
        if (isset($enrolments[48])) {
            $finish($enrolments[48]['id'], 'withdrawn', null, 0);
        }
    }

    /**
     * The public page published with real copy, a few online applications in
     * different states and some enquiries for the front desk.
     */
    private function publicPage(int $cbd, int $thika): void
    {
        $pages = $this->container->get(PublicPageService::class);
        $pages->saveSettings([
            'is_published' => '1',
            'primary_colour' => '#0E7490',
            'template' => 'classic',
            'tagline' => 'Learn to drive with Nairobi’s most patient instructors.',
            'about_text' => "Makini Driving School has trained careful, confident drivers since 2012.\n"
                . "From our Nairobi CBD and Thika Road branches we take you from your first provisional licence "
                . "to the NTSA test, in dual-control cars with patient, licensed instructors.\n"
                . "We teach the full NTSA Fourth Schedule syllabus: classroom theory, yard manoeuvres, "
                . "town and highway driving, then a mock test before we book you for the real one.",
            'requirements_text' => "National ID or passport\nTwo passport photos\nProvisional driving licence (we help you apply on eCitizen)\nComfortable shoes for driving",
            'whatsapp_phone' => '0711456780',
            'accepts_applications' => '1',
            'show_about' => '1', 'show_stats' => '1', 'show_branches' => '1', 'show_requirements' => '1',
            'show_pass_rate' => '0', 'show_fleet' => '0',
        ]);

        $nationalId = (string) $this->lookups()->idFor('id_document_types', 'national_id');
        $applicants = [
            ['Brian', 'Kiprotich', 'Sang', '0713550201', $cbd, 'b_manual'],
            ['Mercy', 'Wangui', 'Irungu', '0713550202', $cbd, 'b_auto'],
            ['Dennis', 'Ochieng', 'Odero', '0713550203', $thika, 'boda'],
            ['Linet', 'Chepkemoi', 'Bii', '0713550204', $thika, 'b_manual'],
        ];
        $applicationIds = [];
        foreach ($applicants as $i => [$first, $middle, $last, $phone, $branchId, $key]) {
            $applicationIds[] = (int) $pages->apply([
                'branch_id' => (string) $branchId, 'course_id' => (string) $this->courses[$key],
                'first_name' => $first, 'middle_name' => $middle, 'last_name' => $last,
                'phone' => $phone, 'id_document_type_id' => $nationalId,
                'id_number' => (string) (33100000 + $i * 421),
                'date_of_birth' => sprintf('199%d-%02d-%02d', $i % 10, 3 + $i, 4 + $i),
                'accepted_terms' => 'on',
            ])['id'];
        }

        // Different states: two still waiting for a deposit, one paid, one admitted.
        $apps = $this->container->get(ApplicationService::class);
        $apps->markPaid($applicationIds[2]);
        $apps->markPaid($applicationIds[3]);
        $apps->admit($applicationIds[3]);

        foreach ([
            ['Kevin', 'Maina', '0713550311', $cbd, 'b_auto', 'Do you have evening classes? I work until 5pm.'],
            ['Sharon', 'Awuor', '0713550312', $cbd, null, 'How long does the whole course take from start to the test?'],
            ['Antony', 'Kilonzi', '0713550313', $thika, 'truck', 'I have a B licence, what do I need to upgrade to C1?'],
            ['Joy', 'Nyaboke', '0713550314', $thika, null, 'Please call me back about joining next month.'],
        ] as [$first, $last, $phone, $branchId, $key, $message]) {
            $pages->enquire([
                'branch_id' => (string) $branchId,
                'course_id' => $key === null ? '' : (string) $this->courses[$key],
                'first_name' => $first, 'last_name' => $last, 'phone' => $phone, 'message' => $message,
            ]);
        }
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

    private function lookups(): LookupRepository
    {
        return $this->container->get(LookupRepository::class);
    }

    /** Course keys cycled over each branch's learners, matching the instructors and cars it has. */
    private const CBD_COURSES = [
        'b_manual', 'b_auto', 'b_manual', 'boda', 'b_manual', 'taxi', 'b_auto', 'b_manual', 'refresher',
    ];

    private const THIKA_COURSES = [
        'b_manual', 'b_auto', 'truck', 'b_manual', 'psv', 'boda', 'b_manual', 'bus', 'b_auto', 'refresher', 'b_manual', 'psv',
    ];

    /** @var list<array{string, ?string, string, string}> [first, middle, last, gender] */
    private const CBD_LEARNERS = [
        ['Brian', 'Kiprop', 'Too', 'male'],
        ['Sharon', 'Wambui', 'Mwangi', 'female'],
        ['Kevin', 'Odhiambo', 'Owino', 'male'],
        ['Mercy', 'Njeri', 'Thuo', 'female'],
        ['Dennis', 'Kipkoech', 'Rotich', 'male'],
        ['Beatrice', 'Atieno', 'Ouma', 'female'],
        ['Samuel', 'Muriithi', 'Ndegwa', 'male'],
        ['Cynthia', 'Moraa', 'Onsongo', 'female'],
        ['Victor', 'Barasa', 'Simiyu', 'male'],
        ['Esther', 'Wangari', 'Kinyua', 'female'],
        ['Collins', 'Kiptanui', 'Cheruiyot', 'male'],
        ['Diana', 'Awino', 'Ochieng', 'female'],
        ['Felix', 'Mutiso', 'Ndolo', 'male'],
        ['Naomi', 'Wanjiru', 'Karimi', 'female'],
        ['George', 'Omondi', 'Ogolla', 'male'],
        ['Lilian', 'Chepchumba', 'Koech', 'female'],
        ['Patrick', 'Kimani', 'Gathogo', 'male'],
        ['Susan', 'Achieng', 'Owuor', 'female'],
        ['Anthony', 'Ndungu', 'Waweru', 'male'],
        ['Lydia', 'Jepkemboi', 'Sang', 'female'],
        ['Moses', 'Ochieng', 'Oduya', 'male'],
        ['Ruth', 'Nyaguthii', 'Macharia', 'female'],
        ['Edwin', 'Kipkorir', 'Langat', 'male'],
        ['Christine', 'Adhiambo', 'Juma', 'female'],
        ['Francis', 'Mutuku', 'Wambua', 'male'],
        ['Gladys', 'Wangeci', 'Mugo', 'female'],
    ];

    /** @var list<array{string, ?string, string, string}> [first, middle, last, gender] */
    private const THIKA_LEARNERS = [
        ['Martin', 'Kilonzo', 'Musyoka', 'male'],
        ['Nancy', 'Njoki', 'Mburu', 'female'],
        ['John', 'Ouma', 'Okoth', 'male'],
        ['Faith', 'Mwikali', 'Kioko', 'female'],
        ['Stephen', 'Chege', 'Gathii', 'male'],
        ['Brenda', 'Nasimiyu', 'Wafula', 'female'],
        ['Daniel', 'Okello', 'Otieno', 'male'],
        ['Peris', 'Wanjiku', 'Njenga', 'female'],
        ['Isaac', 'Kipkemoi', 'Yator', 'male'],
        ['Vivian', 'Kwamboka', 'Mogaka', 'female'],
        ['Robert', 'Mwangi', 'Kuria', 'male'],
        ['Eunice', 'Achieng', 'Ogutu', 'female'],
        ['Simon', 'Njoroge', 'Kimemia', 'male'],
        ['Jackline', 'Jelagat', 'Korir', 'female'],
        ['Charles', 'Oduor', 'Nyapola', 'male'],
        ['Emily', 'Nyambura', 'Wachira', 'female'],
        ['Geoffrey', 'Barasa', 'Makokha', 'male'],
        ['Irene', 'Wanjala', 'Nakhumicha', 'female'],
        ['Kelvin', 'Kipchumba', 'Rono', 'male'],
        ['Maureen', 'Aoko', 'Owuondo', 'female'],
        ['Nicholas', 'Mutinda', 'Kimeu', 'male'],
        ['Olive', 'Cherono', 'Busienei', 'female'],
        ['Paul', 'Muthama', 'Kiilu', 'male'],
        ['Stella', 'Atieno', 'Akoth', 'female'],
        ['Titus', 'Kiprop', 'Limo', 'male'],
        ['Winnie', 'Nyanchama', 'Ombati', 'female'],
    ];
}
