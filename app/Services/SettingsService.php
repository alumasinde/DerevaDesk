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
    public const DEFAULTS = ['learner_no_prefix' => 'L', 'receipt_footer' => ''];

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
}
