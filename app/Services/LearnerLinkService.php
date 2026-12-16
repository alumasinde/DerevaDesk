<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\Router;
use App\Core\Session;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Repositories\EnrolmentRepository;
use App\Repositories\LearnerLinkRepository;
use App\Repositories\SmsLogRepository;
use App\Support\PersonName;

/**
 * The learner's own link: sent by staff by SMS, opened with a one-time code
 * sent to the learner's phone. See docs/12-lessons-and-fleet.md.
 */
final class LearnerLinkService
{
    public const LINK_DAYS = 30;
    public const CODE_MINUTES = 10;
    public const CODE_TRIES = 5;
    public const SESSION_MINUTES = 30;
    /** A new code at most once a minute per link. */
    private const CODE_GAP_SECONDS = 60;

    public function __construct(
        private readonly Database $db,
        private readonly LearnerLinkRepository $links,
        private readonly EnrolmentRepository $enrolments,
        private readonly LearnerService $learners,
        private readonly LessonService $lessons,
        private readonly SmsService $sms,
        private readonly SmsLogRepository $smsLog,
        private readonly StkPushService $stk,
        private readonly AuditService $audit,
        private readonly Auth $auth,
        private readonly Session $session,
        private readonly TenantContext $tenant,
        private readonly Router $router,
        private readonly Config $config,
    ) {
    }

    /** Staff send a new link; the old one stops working. Returns the link id. */
    public function send(int $learnerId): int
    {
        $learner = $this->learners->find($learnerId, 'learners.send_link');
        $token = bin2hex(random_bytes(32));
        $url = rtrim($this->config->string('APP_URL'), '/') . $this->router->url('learner.link', ['school' => $this->tenant->slug(), 'token' => $token]);
        $message = sprintf('%s: Hi %s, see your balance and lessons and pay here: %s', $this->sms->schoolName(), (string) $learner['first_name'], $url);

        [$id, $smsId] = $this->db->transaction(function () use ($learner, $token, $message): array {
            $this->links->endForLearner((int) $learner['id']);
            $id = $this->links->create([
                'learner_id' => (int) $learner['id'],
                'token_hash' => hash('sha256', $token),
                'expires_at' => gmdate('Y-m-d H:i:s', time() + self::LINK_DAYS * 86400),
                'sent_by_user_id' => $this->auth->id(),
            ]);
            $smsId = $this->sms->queue('other', (string) $learner['phone'], $message, 'learner_link', $id, null, (int) $learner['branch_id']);
            if ($smsId === null) {
                throw ValidationException::single('_form', "The learner's phone number can't take SMS. Fix it first.");
            }
            $this->audit->record('send_link', 'learner', (int) $learner['id'], ['link_id' => $id]);
            return [$id, $smsId];
        });
        $this->deliverAndHide($smsId, $message, $token, '[link]');
        return $id;
    }

    /**
     * Sends a message with a secret now, and once it has left, keeps only a masked
     * copy in the SMS log. If the provider asks to retry, the cron job sends it.
     */
    private function deliverAndHide(int $smsId, string $message, string $secret, string $mask): void
    {
        if ($this->sms->deliver($smsId) !== 'queued') {
            $this->smsLog->update($smsId, ['message' => str_replace($secret, $mask, $message)]);
        }
    }

    /** @return array<string, mixed>|null the learner's live link, for the staff page */
    public function current(int $learnerId): ?array
    {
        return $this->links->latestForLearner($learnerId, gmdate('Y-m-d H:i:s'));
    }

    /** The link for a token, or 404 when it is unknown, ended or expired. @return array<string, mixed> */
    public function open(string $token): array
    {
        if (!preg_match('/^[a-f0-9]{64}$/', $token)) {
            throw HttpException::notFound();
        }
        return $this->links->findLive(hash('sha256', $token), gmdate('Y-m-d H:i:s')) ?? throw HttpException::notFound();
    }

    private static function sessionKey(array $link): string
    {
        return 'learner_link.' . (int) $link['id'];
    }

    /** Has this browser given the right code in the last 30 minutes? @param array<string, mixed> $link */
    public function isOpen(array $link): bool
    {
        $until = $this->session->get(self::sessionKey($link));
        return is_int($until) && $until > time();
    }

    /** Sends a 6-digit code to the learner's phone on file. @param array<string, mixed> $link */
    public function sendCode(array $link): void
    {
        if ($link['code_expires_at'] !== null && strtotime($link['code_expires_at'] . ' UTC') - self::CODE_MINUTES * 60 + self::CODE_GAP_SECONDS > time()) {
            throw ValidationException::single('code', 'A code was sent less than a minute ago. Wait a moment for the SMS.');
        }
        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $this->links->update((int) $link['id'], [
            'code_hash' => password_hash($code, PASSWORD_DEFAULT),
            'code_expires_at' => gmdate('Y-m-d H:i:s', time() + self::CODE_MINUTES * 60),
            'code_attempts' => 0,
        ]);
        $message = sprintf('%s: Your code is %s. It works for %d minutes. Do not share it.', $this->sms->schoolName(), $code, self::CODE_MINUTES);
        $smsId = $this->sms->queue('one_time_code', (string) $link['phone'], $message, 'learner_link', (int) $link['id'], null, (int) $link['branch_id']);
        if ($smsId === null) {
            throw ValidationException::single('code', 'Your phone number on file cannot take SMS. Ask the school to fix it.');
        }
        // Send now rather than wait for the next cron run, then hide the code in the SMS log.
        $this->deliverAndHide($smsId, $message, $code, '******');
    }

    /** Checks the code; the right one opens the link in this browser for 30 minutes. @param array<string, mixed> $link */
    public function verify(array $link, string $code): void
    {
        $code = preg_replace('/\D+/', '', $code) ?? '';
        // The wrong-try count must be saved even though the answer is an error, so
        // the transaction returns the error and it is thrown after the commit.
        $error = $this->db->transaction(function () use ($link, $code): ?string {
            $this->links->lock((int) $link['id']);
            $fresh = $this->links->find((int) $link['id']) ?? throw HttpException::notFound();
            if ($fresh['code_hash'] === null || $fresh['code_expires_at'] === null || strtotime($fresh['code_expires_at'] . ' UTC') <= time()) {
                return 'That code has expired. Ask for a new one.';
            }
            $tries = (int) $fresh['code_attempts'];
            if ($tries >= self::CODE_TRIES) {
                return 'Too many wrong tries. Ask for a new code.';
            }
            if ($code === '' || !password_verify($code, (string) $fresh['code_hash'])) {
                $this->links->update((int) $link['id'], ['code_attempts' => $tries + 1]);
                $left = self::CODE_TRIES - $tries - 1;
                return $left > 0 ? "That code is not right. {$left} " . ($left === 1 ? 'try' : 'tries') . ' left.' : 'Too many wrong tries. Ask for a new code.';
            }
            $now = gmdate('Y-m-d H:i:s');
            $this->links->update((int) $link['id'], ['code_hash' => null, 'code_expires_at' => null, 'code_attempts' => 0, 'verified_at' => $fresh['verified_at'] ?? $now, 'last_used_at' => $now]);
            return null;
        });
        if ($error !== null) {
            throw ValidationException::single('code', $error);
        }
        $this->session->regenerate();
        $this->session->set(self::sessionKey($link), time() + self::SESSION_MINUTES * 60);
    }

    /**
     * What the learner sees: each enrolment with balance, lessons done and left,
     * the next lesson and the test date.
     *
     * @param array<string, mixed> $link
     * @return list<array<string, mixed>>
     */
    public function enrolments(array $link): array
    {
        $rows = [];
        foreach ($this->enrolments->forLearner((int) $link['learner_id']) as $e) {
            if (in_array($e['status_code'], ['withdrawn'], true)) {
                continue;
            }
            $progress = $this->lessons->progress($e, (int) $e['course_lessons']);
            $next = $progress['next'];
            $rows[] = $e + [
                'lessons_done' => $progress['done'],
                'lessons_left' => $progress['left'],
                'next_lesson' => $next === null ? null : [
                    'starts_at' => $next['starts_at'], 'ends_at' => $next['ends_at'], 'type_name' => $next['type_name'],
                    'instructor' => PersonName::shortFromRow($next, 'instructor_'), 'plate' => $next['plate'],
                ],
            ];
        }
        return $rows;
    }

    /** The learner asks for the M-Pesa prompt on their own phone. @param array<string, mixed> $link */
    public function pay(array $link, int $enrolmentId, array $input): int
    {
        if (!$this->isOpen($link)) {
            throw HttpException::forbidden();
        }
        $enrolment = $this->enrolments->find($enrolmentId);
        if ($enrolment === null || (int) $enrolment['learner_id'] !== (int) $link['learner_id']) {
            throw HttpException::notFound();
        }
        $this->links->update((int) $link['id'], ['last_used_at' => gmdate('Y-m-d H:i:s')]);
        return $this->stk->pushForLearner($enrolment, (string) $link['phone'], $input);
    }
}
