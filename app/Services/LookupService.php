<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\LookupRepository;
use App\Support\Validator;

/**
 * The lookup lists platform staff can change from the platform portal.
 *
 * Code always refers to a value by its `code`, which never changes. Staff can rename a value,
 * describe it and move it up or down on any list here. On an open list (values people pick,
 * such as licence classes) they can also add values and switch them off; on a fixed list
 * the code depends on every value, so it can only be renamed and reordered.
 * Lists that people never see (audit actions, M-Pesa internals) are not offered.
 */
final class LookupService
{
    /** URL key => [table, name, what it is, open]. */
    public const LISTS = [
        'licence-classes' => ['licence_classes', 'Licence classes', 'NTSA classes that courses teach.', true],
        'genders' => ['genders', 'Genders', 'Choices for a learner\'s gender.', true],
        'id-document-types' => ['id_document_types', 'ID documents', 'Documents a learner can show to prove who they are.', true],
        'guardian-relationships' => ['guardian_relationships', 'Guardian relationships', 'Who a learner\'s parent or guardian is to them.', true],
        'refund-methods' => ['refund_methods', 'Refund methods', 'How money goes back to a learner.', true],
        'school-statuses' => ['school_statuses', 'School statuses', 'Where a school\'s account stands.', false],
        'enrolment-statuses' => ['enrolment_statuses', 'Enrolment statuses', 'Where a learner\'s course stands.', false],
        'payment-plan-types' => ['payment_plan_types', 'Payment plans', 'Ways a learner pays for a course.', false],
        'payment-methods' => ['payment_methods', 'Payment methods', 'How a learner paid.', false],
        'test-results' => ['test_results', 'Test results', 'Results of the NTSA test.', false],
        'lesson-types' => ['lesson_types', 'Lesson types', 'Kinds of lesson in the diary.', false],
        'lesson-statuses' => ['lesson_statuses', 'Lesson statuses', 'Where a booked lesson stands.', false],
        'alert-types' => ['alert_types', 'Alert types', 'Compliance alerts the app raises.', false],
        'legal-documents' => ['legal_document_types', 'Legal documents', 'The terms and policy a school accepts.', false],
        'invoice-statuses' => ['invoice_statuses', 'Invoice statuses', 'Where a subscription invoice stands.', false],
        'status-components' => ['status_components', 'Status page parts', 'Parts shown on the public status page.', false],
        'status-levels' => ['status_levels', 'Status levels', 'How well a part on the status page works.', false],
        'status-incident-states' => ['status_incident_states', 'Incident stages', 'Where an incident on the status page stands.', false],
    ];

    public function __construct(
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array{key: string, table: string, name: string, about: string, open: bool} */
    public function list(string $key): array
    {
        $list = self::LISTS[$key] ?? throw HttpException::notFound();
        return ['key' => $key, 'table' => $list[0], 'name' => $list[1], 'about' => $list[2], 'open' => $list[3]];
    }

    /** @return list<array<string, mixed>> every list with its value counts */
    public function lists(): array
    {
        $lists = [];
        foreach (array_keys(self::LISTS) as $key) {
            $list = $this->list($key);
            $rows = $this->lookups->all($list['table']);
            $list['count'] = count($rows);
            $list['off'] = count(array_filter($rows, static fn (array $r): bool => (int) $r['is_active'] === 0));
            $lists[] = $list;
        }
        return $lists;
    }

    /** @return list<array<string, mixed>> */
    public function values(string $key): array
    {
        return $this->lookups->all($this->list($key)['table']);
    }

    /** @return array<string, mixed> */
    public function value(string $key, int $id): array
    {
        return $this->lookups->find($this->list($key)['table'], $id) ?? throw HttpException::notFound();
    }

    /** @param array<string, mixed> $input code, name, description */
    public function add(string $key, array $input): int
    {
        $this->auth->require('platform.lookups.create');
        $list = $this->list($key);
        if (!$list['open']) {
            throw new HttpException(403, 'The app relies on every value of this list, so values can\'t be added.');
        }
        $v = new Validator($input);
        $code = trim($v->raw('code'));
        if ($code === '') {
            $v->error('code', 'Enter a code.');
        } elseif (!preg_match('/^[A-Za-z0-9_]{1,50}$/', $code)) {
            $v->error('code', 'Use up to 50 letters, digits or underscores.');
        } elseif ($this->lookups->codeTaken($list['table'], $code)) {
            $v->error('code', 'Another value already has this code.');
        }
        $values = [
            'code' => $code,
            'name' => $v->text('name', 'a name', true, 100),
            'description' => $v->text('description', 'a description', false, 255),
        ];
        $v->throwIfFailed();
        $id = $this->lookups->add($list['table'], $values);
        $this->audit->record('create', 'lookup', $id, ['list' => $list['table'], 'code' => $code, 'name' => $values['name']], null);
        return $id;
    }

    /** @param array<string, mixed> $input name, description, sort_order, is_active */
    public function change(string $key, int $id, array $input): void
    {
        $this->auth->require('platform.lookups.update');
        $list = $this->list($key);
        $row = $this->value($key, $id);
        $v = new Validator($input);
        $values = [
            'name' => $v->text('name', 'a name', true, 100),
            'description' => $v->text('description', 'a description', false, 255),
            'sort_order' => $v->integer('sort_order', 'a position', 0, 30000),
        ];
        if ($list['open']) {
            $values['is_active'] = $v->boolean('is_active') ? 1 : 0;
            if ($values['is_active'] === 0 && count(array_filter($this->values($key), static fn (array $r): bool => (int) $r['is_active'] === 1 && (int) $r['id'] !== $id)) === 0) {
                $v->error('is_active', 'Keep at least one value switched on.');
            }
        }
        $v->throwIfFailed();
        $changes = AuditService::diff($row, $values);
        if ($changes === []) {
            return;
        }
        $this->lookups->change($list['table'], $id, $values);
        $this->audit->record('update', 'lookup', $id, ['list' => $list['table'], 'code' => $row['code']] + $changes, null);
    }
}
