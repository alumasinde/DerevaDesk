<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\HttpException;
use App\Core\Session;
use App\Core\ValidationException;
use App\Repositories\RateLimitRepository;
use App\Repositories\UserRepository;
use App\Support\Phone;

/**
 * Sign-in by email or phone with a password. Failed tries are limited per
 * identifier and per IP address; the error never says which part was wrong.
 */
final class AuthService
{
    /** One-tap demo roles (APP_DEMO=1): button value => role template the account holds. */
    public const DEMO_ROLES = [
        'administrator' => 'owner',
        'finance' => 'accounts_clerk',
        'tutor' => 'instructor',
    ];

    public function __construct(
        private readonly UserRepository $users,
        private readonly RateLimitRepository $limits,
        private readonly Session $session,
        private readonly Config $config,
        private readonly AuditService $audit,
    ) {
    }

    /** @return array<string, mixed> the signed-in user */
    public function attempt(string $identifier, string $password, string $ip): array
    {
        $identifier = mb_strtolower(trim($identifier));
        if ($identifier === '' || $password === '') {
            throw new ValidationException(['_form' => 'Enter your email or phone and your password.']);
        }
        $max = $this->config->int('LOGIN_MAX_ATTEMPTS', 5);
        $decay = $this->config->int('LOGIN_DECAY_MINUTES', 15) * 60;
        $keys = ['login:id:' . hash('sha256', $identifier), 'login:ip:' . $ip];
        if ($this->limits->hits($keys[0]) >= $max || $this->limits->hits($keys[1]) >= $max * 4) {
            throw new HttpException(429, 'Too many sign-in tries. Wait ' . intdiv($decay, 60) . ' minutes and try again.', ['Retry-After' => (string) $decay]);
        }

        $user = $this->users->findForLoginAcrossSchools($identifier, Phone::normalise($identifier));
        $valid = $user !== null && password_verify($password, (string) $user['password_hash']);
        if (!$valid) {
            // Spend the same time whether or not the account exists.
            if ($user === null) {
                password_verify($password, '$2y$10$T71EAEWWZZMrm9jZ77qoy.HNukmNco6eLMhtD99pl4hzAdh3iEXYi');
            }
            foreach ($keys as $key) {
                $this->limits->hit($key, $decay);
            }
            if ($user !== null) {
                $this->audit->record('login_failed', 'user', (int) $user['id'], null, $user['school_id'] === null ? null : (int) $user['school_id'], (int) $user['id']);
            }
            throw new ValidationException(['_form' => "That email or phone and password don't match an account."]);
        }
        if ((int) $user['is_active'] !== 1 || ($user['school_id'] !== null && $user['school_slug'] === null)) {
            throw new ValidationException(['_form' => 'This account is switched off. Ask your school owner to turn it back on.']);
        }

        $this->limits->clear($keys[0]);
        if (password_needs_rehash((string) $user['password_hash'], PASSWORD_DEFAULT)) {
            $this->users->updateSelf((int) $user['id'], ['password_hash' => password_hash($password, PASSWORD_DEFAULT)]);
        }
        $this->signIn($user);
        return $user;
    }

    /**
     * Demo-box sign-in (APP_DEMO=1): a role button stands in for the password and
     * signs in the demo school's matching account. Only on a server that exists
     * to show the demo; the route and login page hide themselves otherwise.
     *
     * @return array<string, mixed> the signed-in user
     */
    public function attemptDemo(string $role): array
    {
        if (!$this->config->bool('APP_DEMO')) {
            throw HttpException::notFound();
        }
        $template = self::DEMO_ROLES[$role] ?? null;
        if ($template === null) {
            throw new ValidationException(['_form' => 'Pick a role to look around with.']);
        }
        $user = $this->users->findForDemoRole($this->config->string('DEMO_SCHOOL', 'makini'), $template);
        if ($user === null) {
            throw new ValidationException(['_form' => 'That demo account is not set up. Add the demo school again.']);
        }
        $this->signIn($user);
        return $user;
    }

    /** Session start shared by password sign-in and demo role sign-in. @param array<string, mixed> $user */
    private function signIn(array $user): void
    {
        $this->users->updateSelf((int) $user['id'], ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->session->regenerate();
        $this->session->forget('_perms');
        $this->session->set('user_id', (int) $user['id']);
        $this->session->set('pw_stamp', Auth::passwordStamp((string) ($this->users->findForSessionAcrossSchools((int) $user['id'])['password_hash'] ?? '')));
        $this->session->set('last_seen', time());
        $this->audit->record('login', 'user', (int) $user['id'], null, $user['school_id'] === null ? null : (int) $user['school_id'], (int) $user['id']);
    }

    /** Signs in an owner who has just confirmed their sign-up by SMS code. */
    public function signInAfterSignup(int $userId, int $schoolId): void
    {
        $this->users->updateSelf($userId, ['last_login_at' => gmdate('Y-m-d H:i:s')]);
        $this->session->regenerate();
        $this->session->forget('_perms');
        $this->session->set('user_id', $userId);
        $this->session->set('pw_stamp', Auth::passwordStamp((string) ($this->users->findForSessionAcrossSchools($userId)['password_hash'] ?? '')));
        $this->session->set('last_seen', time());
        $this->audit->record('login', 'user', $userId, null, $schoolId, $userId);
    }

    public function logout(?int $userId, ?int $schoolId): void
    {
        if ($userId !== null) {
            $this->audit->record('logout', 'user', $userId, null, $schoolId, $userId);
        }
        $this->session->clear();
    }

    /** Changes the signed-in user's own password. Off on a demo box so visitors can't lock each other out. */
    public function changePassword(array $user, string $current, string $new, string $confirm): void
    {
        if ($this->config->bool('APP_DEMO')) {
            throw new ValidationException(['_form' => 'Password changes are off on this demo.']);
        }
        $errors = [];
        if (!password_verify($current, (string) $user['password_hash'])) {
            $errors['current_password'] = "That isn't your current password.";
        }
        $errors += self::passwordErrors($new, $confirm, 'password');
        if ($new !== '' && $new === $current) {
            $errors['password'] ??= 'Choose a password different from the current one.';
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $hash = password_hash($new, PASSWORD_DEFAULT);
        $this->users->updateSelf((int) $user['id'], [
            'password_hash' => $hash,
            'must_change_password' => 0,
        ]);
        // This session carries on with the new password; every other one ends.
        $this->session->regenerateId();
        $this->session->set('pw_stamp', Auth::passwordStamp($hash));
        $this->audit->record('password_change', 'user', (int) $user['id'], null, $user['school_id'] === null ? null : (int) $user['school_id'], (int) $user['id']);
    }

    /** @return array<string, string> */
    public static function passwordErrors(string $password, string $confirm, string $field): array
    {
        if (mb_strlen($password) < 10) {
            return [$field => 'Use at least 10 characters.'];
        }
        if (mb_strlen($password) > 200) {
            return [$field => 'Use at most 200 characters.'];
        }
        if ($password !== $confirm) {
            return [$field . '_confirmation' => "The two passwords don't match."];
        }
        return [];
    }
}
