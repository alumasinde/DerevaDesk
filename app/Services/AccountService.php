<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Repositories\UserRepository;

/** The signed-in person's own choices on their account page. */
final class AccountService
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly Auth $auth,
        private readonly AuditService $audit,
    ) {
    }

    /** Turns product news and offers on or off. Anything that sends marketing picks only users with it on. */
    public function setMarketing(int $userId, bool $on): void
    {
        $user = $this->auth->user();
        if ($user === null || (int) $user['id'] !== $userId) {
            return;
        }
        if ((int) ($user['marketing_opt_in'] ?? 0) === ($on ? 1 : 0)) {
            return;
        }
        $this->users->updateSelf($userId, ['marketing_opt_in' => $on ? 1 : 0, 'marketing_opt_in_changed_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit->record('marketing_change', 'user', $userId, ['marketing_opt_in' => $on]);
    }
}
