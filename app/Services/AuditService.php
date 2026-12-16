<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Request;
use App\Core\TenantContext;
use App\Repositories\AuditRepository;
use App\Repositories\LookupRepository;

/** Writes the audit trail for changes that matter (money, roles, settings, sign-ins). */
final class AuditService
{
    public function __construct(
        private readonly AuditRepository $audit,
        private readonly LookupRepository $lookups,
        private readonly Auth $auth,
        private readonly TenantContext $tenant,
        private readonly Request $request,
    ) {
    }

    /** @param array<string, mixed>|null $details */
    public function record(string $action, string $subjectType, ?int $subjectId, ?array $details = null, ?int $schoolId = null, ?int $userId = null): void
    {
        $this->audit->record([
            'school_id' => $schoolId ?? ($this->tenant->has() ? $this->tenant->schoolId() : null),
            'user_id' => $userId ?? $this->auth->id(),
            'audit_action_id' => $this->lookups->idFor('audit_actions', $action),
            'subject_type' => $subjectType,
            'subject_id' => $subjectId,
            'details' => $details === null ? null : json_encode($details, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            'ip_address' => $this->request->ip(),
            'at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    /**
     * Only the fields that changed, for an update's details.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     * @return array<string, array{0: mixed, 1: mixed}>
     */
    public static function diff(array $before, array $after): array
    {
        $changes = [];
        foreach ($after as $key => $value) {
            $old = $before[$key] ?? null;
            if ((string) $old !== (string) $value) {
                $changes[$key] = [$old, $value];
            }
        }
        return $changes;
    }
}
