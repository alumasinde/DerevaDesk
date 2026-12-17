<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\TenantContext;
use App\Repositories\SchoolRepository;
use App\Repositories\SettingRepository;
use App\Support\Validator;

/** School details and per-school settings that fall back to .env values. */
final class SettingsService
{
    public const DEFAULTS = [
        'learner_no_prefix' => 'L',
        'receipt_footer' => '',
        'sms_school_name' => '',
        'sms_receipts_enabled' => '1',
        'reminders_enabled' => '1',
        'reminder_days_before' => '2',
        'reminder_days_after' => '3',
        'lesson_buffer_minutes' => '15',
        'road_before_theory' => 'warn',
        'alert_sms_enabled' => '1',
    ];

    public function __construct(
        private readonly SettingRepository $settings,
        private readonly SchoolRepository $schools,
        private readonly TenantContext $tenant,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, string> */
    public function all(): array
    {
        return array_filter($this->settings->all(), static fn (?string $v): bool => $v !== null) + self::DEFAULTS;
    }

    /** @param array<string, mixed> $input */
    public function update(array $input): void
    {
        $v = new Validator($input);
        $school = [
            'name' => $v->text('name', 'the school name', true, 150),
            'phone' => $v->phone('phone', false),
            'email' => $v->email('email'),
            'ntsa_licence_no' => $v->text('ntsa_licence_no', 'the NTSA licence number', false, 50),
            'licence_expires_on' => $v->date('licence_expires_on', 'the licence expiry', false),
        ];
        $settings = [
            'learner_no_prefix' => strtoupper((string) $v->text('learner_no_prefix', 'a learner number prefix', true, 5)),
            'receipt_footer' => (string) $v->text('receipt_footer', 'a receipt footer', false, 255),
            'lesson_buffer_minutes' => (string) ($v->integer('lesson_buffer_minutes', 'the travel buffer', 0, 120, false) ?? 15),
            'road_before_theory' => in_array((string) $v->raw('road_before_theory'), ['warn', 'block'], true) ? (string) $v->raw('road_before_theory') : 'warn',
        ];
        if (!preg_match('/^[A-Z]{1,5}$/', $settings['learner_no_prefix'])) {
            $v->error('learner_no_prefix', 'Use 1 to 5 letters, like L or TK.');
        }
        $v->throwIfFailed();

        $before = $this->tenant->school() + $this->all();
        $this->schools->updateOwn($this->tenant->schoolId(), $school);
        foreach ($settings as $key => $value) {
            $this->settings->set($key, $value);
        }
        $this->tenant->set(array_merge($this->tenant->school(), $school));
        $this->audit->record('update', 'settings', $this->tenant->schoolId(), AuditService::diff($before, $school + $settings));
    }

    /** Minutes kept free before and after each lesson for the same instructor or car. */
    public function lessonBufferMinutes(): int
    {
        return max(0, min(120, (int) $this->all()['lesson_buffer_minutes']));
    }

    /** Road lessons booked before theory is done: 'warn' or 'block'. */
    public function roadBeforeTheory(): string
    {
        return $this->all()['road_before_theory'] === 'block' ? 'block' : 'warn';
    }

    /** SMS receipts, fee reminders and compliance alert SMS (settings.reminders_manage). @param array<string, mixed> $input */
    public function updateSms(array $input): void
    {
        $v = new Validator($input);
        $values = [
            'sms_school_name' => (string) $v->text('sms_school_name', 'the name in SMS', false, 30),
            'sms_receipts_enabled' => $v->boolean('sms_receipts_enabled') ? '1' : '0',
            'reminders_enabled' => $v->boolean('reminders_enabled') ? '1' : '0',
            'alert_sms_enabled' => $v->boolean('alert_sms_enabled') ? '1' : '0',
            'reminder_days_before' => (string) $v->integer('reminder_days_before', 'days before', 0, 14),
            'reminder_days_after' => (string) $v->integer('reminder_days_after', 'days after', 1, 30),
        ];
        $v->throwIfFailed();
        $before = $this->all();
        foreach ($values as $key => $value) {
            $this->settings->set($key, $value);
        }
        $this->audit->record('update', 'settings', $this->tenant->schoolId(), AuditService::diff($before, $values));
    }
}
