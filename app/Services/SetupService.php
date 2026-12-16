<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Database;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Repositories\SetupRepository;

/**
 * The guided set-up after sign-up: pick the licence classes taught with their prices,
 * add cars and instructors, add the Paybill or Till (optional) and enrol a first learner.
 * Each step is done when the school has the thing it asks for. See docs/14-self-serve-and-billing.md.
 */
final class SetupService
{
    public function __construct(
        private readonly SetupRepository $setup,
        private readonly LookupRepository $lookups,
        private readonly CourseService $courses,
        private readonly Database $db,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /**
     * The checklist: key, title, what it is for, whether it is done, whether it can be skipped,
     * and the route that does it (null when the step is on the set-up page itself).
     *
     * @return list<array{key: string, title: string, text: string, done: bool, optional: bool, route: ?string, perm: string}>
     */
    public function steps(): array
    {
        $done = $this->setup->done();
        return [
            ['key' => 'courses', 'title' => 'Pick the classes you teach and set prices', 'text' => 'Each class becomes a course you can enrol learners on. You can add more detail later.', 'done' => $done['courses'], 'optional' => false, 'route' => null, 'perm' => 'courses.create'],
            ['key' => 'vehicles', 'title' => 'Add your cars', 'text' => 'Number plates, insurance and inspection dates, so the diary and alerts work.', 'done' => $done['vehicles'], 'optional' => false, 'route' => 'vehicles.create', 'perm' => 'vehicles.create'],
            ['key' => 'instructors', 'title' => 'Add your instructors', 'text' => 'They get their own login to see their lessons for the day.', 'done' => $done['instructors'], 'optional' => false, 'route' => 'instructors.create', 'perm' => 'instructors.create'],
            ['key' => 'mpesa', 'title' => 'Add your Paybill or Till', 'text' => 'Learners then pay by M-Pesa and payments match by themselves. You can skip this: cash and payments you record by hand work without it.', 'done' => $done['mpesa_credentials'], 'optional' => true, 'route' => 'mpesa.settings', 'perm' => 'mpesa.credentials_manage'],
            ['key' => 'learners', 'title' => 'Enrol your first learner', 'text' => 'Add a learner, put them on a course and take the first payment.', 'done' => $done['learners'], 'optional' => false, 'route' => 'learners.create', 'perm' => 'learners.create'],
        ];
    }

    public function finished(): bool
    {
        return $this->setup->completedAt() !== null;
    }

    /** @return array{done: int, total: int} steps done out of the steps that count */
    public function progress(): array
    {
        $steps = array_filter($this->steps(), static fn (array $s): bool => !$s['optional']);
        return ['done' => count(array_filter($steps, static fn (array $s): bool => $s['done'])), 'total' => count($steps)];
    }

    /** @return list<array{value: int, label: string}> */
    public function classes(): array
    {
        return $this->lookups->options('licence_classes');
    }

    /**
     * Makes one course per ticked licence class, with its price and number of lessons.
     *
     * @param list<mixed> $classIds
     * @param array<mixed> $prices class id => price
     * @param array<mixed> $lessons class id => lessons
     */
    public function addCourses(array $classIds, array $prices, array $lessons): int
    {
        $this->auth->require('settings.setup');
        $labels = array_column($this->classes(), 'label', 'value');
        $ids = array_values(array_unique(array_filter(array_map('intval', $classIds), static fn (int $id): bool => isset($labels[$id]))));
        if ($ids === []) {
            throw ValidationException::single('classes', 'Tick at least one class you teach.');
        }
        $errors = [];
        $made = $this->db->transaction(function () use ($ids, $labels, $prices, $lessons, &$errors): int {
            $made = 0;
            foreach ($ids as $id) {
                try {
                    $this->courses->create([
                        'licence_class_id' => (string) $id,
                        'name' => $labels[$id],
                        'price' => (string) ($prices[$id] ?? ''),
                        'lessons' => (string) ($lessons[$id] ?? ''),
                    ]);
                    $made++;
                } catch (ValidationException $e) {
                    foreach ($e->errors as $field => $message) {
                        $errors[$field . '_' . $id] = $labels[$id] . ': ' . $message;
                    }
                }
            }
            if ($errors !== []) {
                throw new ValidationException($errors);
            }
            return $made;
        });
        return $made;
    }

    /** Hides the checklist (the owner can open it again from Settings). */
    public function finish(): void
    {
        $this->auth->require('settings.setup');
        $this->setup->markCompleted($this->db->now());
        $this->audit->record('update', 'school', $this->setup->schoolIdForAudit(), ['setup' => 'finished']);
    }

    public function reopen(): void
    {
        $this->auth->require('settings.setup');
        $this->setup->markCompleted(null);
        $this->audit->record('update', 'school', $this->setup->schoolIdForAudit(), ['setup' => 'reopened']);
    }
}
