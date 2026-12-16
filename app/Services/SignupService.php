<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\ValidationException;
use App\Repositories\PlanRepository;
use App\Repositories\SchoolRepository;
use App\Repositories\SignupRepository;
use App\Repositories\UserRepository;
use App\Sms\SmsSender;
use App\Support\Validator;

/**
 * Public sign-up: the owner gives the school's name and their own details, gets
 * a 6-digit code by SMS and, once the code is right, the school is made on a
 * free trial and the owner is signed in. See docs/14-self-serve-and-billing.md.
 */
final class SignupService
{
    public const CODE_MINUTES = 10;
    public const CODE_GAP_SECONDS = 60;
    public const MAX_ATTEMPTS = 5;
    public const MAX_CODES = 3;
    public const MAX_CODES_PER_PHONE_PER_DAY = 6;
    public const MAX_CODES_PER_IP_PER_DAY = 20;
    public const KEEP_UNFINISHED_HOURS = 48;

    public function __construct(
        private readonly Database $db,
        private readonly SignupRepository $signups,
        private readonly PlanRepository $plans,
        private readonly UserRepository $users,
        private readonly SchoolRepository $schools,
        private readonly SchoolService $schoolService,
        private readonly SmsSender $sender,
        private readonly Config $config,
        private readonly AuditService $audit,
        private readonly LegalService $legal,
    ) {
    }

    public function enabled(): bool
    {
        return $this->config->bool('SIGNUP_ENABLED', true);
    }

    public function requireEnabled(): void
    {
        if (!$this->enabled()) {
            throw HttpException::notFound();
        }
    }

    /** @return list<array<string, mixed>> */
    public function plans(): array
    {
        return $this->plans->all();
    }

    public function defaultPlanId(): ?int
    {
        $plan = $this->plans->findByCode($this->config->string('SIGNUP_DEFAULT_PLAN', 'standard'));
        return $plan === null ? null : (int) $plan['id'];
    }

    /** @return array<string, mixed>|null a sign-up still waiting for its code */
    public function pending(?int $id): ?array
    {
        if ($id === null) {
            return null;
        }
        $signup = $this->signups->find($id);
        return $signup !== null && $signup['completed_at'] === null ? $signup : null;
    }

    /**
     * Checks the form, keeps the details and sends the first code. Returns the sign-up id.
     *
     * @param array<string, mixed> $input
     */
    public function start(array $input, string $ip): int
    {
        $this->requireEnabled();
        $v = new Validator($input);
        $values = [
            'school_name' => $v->text('school_name', "your school's name", true, 120),
            'town' => $v->text('town', 'the town', false, 80),
            'plan_id' => $v->choice('plan_id', 'a plan', array_map(static fn (array $p): int => (int) $p['id'], $this->plans->all())),
            'first_name' => $v->text('first_name', 'your first name', true, 80),
            'middle_name' => $v->text('middle_name', 'your middle name', false, 80),
            'last_name' => $v->text('last_name', 'your last name', true, 80),
            'phone' => $v->phone('phone'),
            'email' => $v->email('email'),
        ];
        if ($values['phone'] !== null && $this->users->phoneTakenAcrossSchools($values['phone'])) {
            $v->error('phone', 'That phone already has an account. Log in instead, or use another number.');
        }
        if ($values['email'] !== null && $this->users->emailTakenAcrossSchools($values['email'])) {
            $v->error('email', 'That email already has an account. Log in instead, or leave it blank.');
        }
        if (!$v->boolean('accept_terms')) {
            $v->error('accept_terms', 'Tick the box to accept the terms of service and privacy policy. You can read both first.');
        }
        foreach (AuthService::passwordErrors((string) ($input['password'] ?? ''), (string) ($input['password_confirmation'] ?? ''), 'password') as $field => $message) {
            $v->error($field, $message);
        }
        $v->throwIfFailed();

        $since = gmdate('Y-m-d H:i:s', time() - 86400);
        if ($this->signups->codesSince('phone', (string) $values['phone'], $since) >= self::MAX_CODES_PER_PHONE_PER_DAY
            || $this->signups->codesSince('ip', $ip, $since) >= self::MAX_CODES_PER_IP_PER_DAY) {
            throw new HttpException(429, 'Too many sign-up codes today. Try again tomorrow, or call us for help.', ['Retry-After' => '86400']);
        }

        $id = $this->signups->create($values + [
            'password_hash' => password_hash((string) $input['password'], PASSWORD_DEFAULT),
            'terms_version' => $this->legal->versions()['terms'],
            'privacy_version' => $this->legal->versions()['privacy'],
            'terms_accepted_at' => $this->db->now(),
            'marketing_opt_in' => $v->boolean('marketing_opt_in') ? 1 : 0,
            'ip' => mb_substr($ip, 0, 45),
        ]);
        $this->sendCode($id);
        return $id;
    }

    /** Sends a new code, at most once a minute and three times per sign-up. */
    public function resend(int $id): void
    {
        $this->requireEnabled();
        $signup = $this->pending($id) ?? throw HttpException::notFound();
        if ((int) $signup['codes_sent'] >= self::MAX_CODES) {
            throw ValidationException::single('code', 'That was the last code for this sign-up. Start again to get a new one.');
        }
        if ($signup['last_code_sent_at'] !== null && strtotime($signup['last_code_sent_at'] . ' UTC') + self::CODE_GAP_SECONDS > time()) {
            throw ValidationException::single('code', 'A code was sent less than a minute ago. Wait a moment for the SMS.');
        }
        $this->sendCode($id);
    }

    private function sendCode(int $id): void
    {
        $signup = $this->signups->find($id) ?? throw HttpException::notFound();
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $now = time();
        $this->signups->update($id, [
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'code_expires_at' => gmdate('Y-m-d H:i:s', $now + self::CODE_MINUTES * 60),
            'code_attempts' => 0,
            'codes_sent' => (int) $signup['codes_sent'] + 1,
            'last_code_sent_at' => gmdate('Y-m-d H:i:s', $now),
        ]);
        $message = sprintf(
            '%s: Your sign-up code is %s. It works for %d minutes. Do not share it.',
            $this->config->string('APP_NAME', 'DerevaDesk'),
            $code,
            self::CODE_MINUTES,
        );
        $sender = $this->config->string('SMS_SENDER_ID', '');
        $result = $this->sender->send((string) $signup['phone'], $message, $sender === '' ? null : $sender);
        if (!$result->ok) {
            throw ValidationException::single('_form', "We couldn't send the SMS just now. Wait a minute and ask for a new code.");
        }
    }

    /**
     * Checks the code. The right one makes the school on a free trial with its owner and returns
     * ['school_id', 'owner_id', 'slug'].
     *
     * @return array{school_id: int, owner_id: int, slug: string}
     */
    public function confirm(int $id, string $code): array
    {
        $this->requireEnabled();
        $code = preg_replace('/\D+/', '', $code) ?? '';
        $outcome = $this->db->transaction(function () use ($id, $code): array {
            $signup = $this->signups->lock($id);
            if ($signup === null || $signup['completed_at'] !== null) {
                throw HttpException::notFound();
            }
            if ($signup['code_hash'] === null || $signup['code_expires_at'] === null || strtotime($signup['code_expires_at'] . ' UTC') <= time()) {
                return ['error' => 'That code has expired. Ask for a new one.'];
            }
            $tries = (int) $signup['code_attempts'];
            if ($tries >= self::MAX_ATTEMPTS) {
                return ['error' => 'Too many wrong tries. Ask for a new code.'];
            }
            if ($code === '' || !password_verify($code, (string) $signup['code_hash'])) {
                $this->signups->update($id, ['code_attempts' => $tries + 1]);
                $left = self::MAX_ATTEMPTS - $tries - 1;
                return ['error' => $left > 0 ? "That code is not right. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Too many wrong tries. Ask for a new code.'];
            }

            $plan = $this->plans->find((int) $signup['plan_id']);
            try {
                $school = $this->schoolService->create([
                    'name' => (string) $signup['school_name'],
                    'slug' => $this->freeSlug((string) $signup['school_name']),
                    'plan' => (string) ($plan['code'] ?? 'standard'),
                    'branch' => 'Main branch',
                    'town' => $signup['town'],
                    'email' => $signup['email'],
                    'setup_done' => false,
                    'owner' => [
                        'first_name' => (string) $signup['first_name'],
                        'middle_name' => $signup['middle_name'],
                        'last_name' => (string) $signup['last_name'],
                        'phone' => (string) $signup['phone'],
                        'email' => $signup['email'],
                        'password_hash' => (string) $signup['password_hash'],
                        'marketing_opt_in' => (int) $signup['marketing_opt_in'] === 1,
                    ],
                ]);
            } catch (ValidationException $e) {
                // Someone took the phone or email between the form and the code.
                return ['error' => (string) (reset($e->errors) ?: 'That phone or email already has an account.')];
            }
            // The versions the owner ticked on the form, kept for the school with when and from where.
            $this->legal->record(
                (int) $school['school_id'],
                (int) $school['owner_id'],
                (string) ($signup['terms_version'] ?? LegalService::DRAFT),
                (string) ($signup['privacy_version'] ?? LegalService::DRAFT),
                (string) ($signup['terms_accepted_at'] ?? $this->db->now()),
                $signup['ip'] === null ? null : (string) $signup['ip'],
            );
            // The password now lives on the owner's account; keep no copy here.
            $this->signups->update($id, ['completed_at' => $this->db->now(), 'code_hash' => null, 'code_expires_at' => null, 'password_hash' => '']);
            $this->audit->record('signup', 'school', $school['school_id'], ['plan' => $plan['code'] ?? null], $school['school_id'], $school['owner_id']);
            return ['school' => $school, 'phone' => $signup['phone'], 'terms_version' => $signup['terms_version'] ?? LegalService::DRAFT, 'privacy_version' => $signup['privacy_version'] ?? LegalService::DRAFT];
        });
        if (isset($outcome['error'])) {
            throw ValidationException::single('code', $outcome['error']);
        }
        $school = $outcome['school'];
        $this->sendCopyOfTerms((string) $outcome['phone'], (string) $outcome['terms_version'], (string) $outcome['privacy_version']);
        return ['school_id' => (int) $school['school_id'], 'owner_id' => (int) $school['owner_id'], 'slug' => (string) $school['slug']];
    }

    /**
     * Sends the owner a link to the terms and privacy policy they accepted, so they keep a copy
     * (Consumer Protection Act, 2012, s.33). The school is made already, so a failed SMS changes nothing.
     */
    private function sendCopyOfTerms(string $phone, string $termsVersion, string $privacyVersion): void
    {
        $url = rtrim($this->config->string('APP_URL'), '/');
        $message = sprintf(
            '%s: Your school is ready. Terms you accepted (version %s): %s/terms Privacy policy (version %s): %s/privacy',
            $this->config->string('APP_NAME', 'DerevaDesk'),
            $termsVersion,
            $url,
            $privacyVersion,
            $url,
        );
        $sender = $this->config->string('SMS_SENDER_ID', '');
        try {
            $this->sender->send($phone, $message, $sender === '' ? null : $sender);
        } catch (\Throwable) {
            // Best effort: the pages are public and linked from every sign-in page.
        }
    }

    /** The school's address from its name, with a number added when taken. */
    private function freeSlug(string $name): string
    {
        $base = substr(SchoolService::slugify($name), 0, 44);
        if (strlen($base) < 2) {
            $base = 'school';
        }
        $slug = $base;
        for ($n = 2; $this->schools->slugTaken($slug); $n++) {
            $slug = $base . '-' . $n;
        }
        return $slug;
    }

    /** Drops sign-ups never confirmed, so their details are not kept. */
    public function prune(): int
    {
        return $this->signups->pruneUnfinished(gmdate('Y-m-d H:i:s', time() - self::KEEP_UNFINISHED_HOURS * 3600));
    }
}
