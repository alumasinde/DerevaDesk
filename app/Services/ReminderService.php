<?php

declare(strict_types=1);

namespace App\Services;

use App\Repositories\EnrolmentRepository;
use App\Repositories\MpesaCredentialRepository;
use App\Support\Money;
use DateTimeImmutable;

/**
 * Fee reminders by SMS from each enrolment's payment plan: one "due" reminder
 * a few days before each instalment, and one "overdue" reminder a few days
 * after, only while that instalment is still unpaid. Each is queued once
 * (dedupe key per enrolment, instalment and stage).
 */
final class ReminderService
{
    /** Overdue reminders are only sent for this many days after they fall due, so switching reminders on doesn't send old ones. */
    private const OVERDUE_WINDOW_DAYS = 7;

    public function __construct(
        private readonly EnrolmentRepository $enrolments,
        private readonly MpesaCredentialRepository $credentials,
        private readonly SettingsService $settings,
        private readonly SmsService $sms,
    ) {
    }

    /** Queues today's reminders for the current school. Returns how many were queued. */
    public function run(string $today): int
    {
        $settings = $this->settings->all();
        if ($settings['reminders_enabled'] !== '1') {
            return 0;
        }
        $before = max(0, (int) $settings['reminder_days_before']);
        $after = max(1, (int) $settings['reminder_days_after']);
        $payTo = $this->payToText();
        $queued = 0;
        foreach ($this->enrolments->owingWithPlan() as $e) {
            $net = (int) Money::toCents($e['price']) - (int) Money::toCents($e['discount']);
            $balance = (int) Money::toCents($e['balance']);
            $paid = $net - $balance;
            foreach (self::schedule($e, $net) as $item) {
                $owed = min($item['cumulative'] - $paid, $balance);
                if ($owed <= 0) {
                    continue;
                }
                $stage = self::stage($item['due_on'], $today, $before, $after);
                if ($stage === null) {
                    continue;
                }
                $message = sprintf(
                    $stage === 'due' ? '%s: Hi %s, %s of your %s fees is due on %s.%s Thank you.' : '%s: Hi %s, %s of your %s fees was due on %s.%s Thank you.',
                    $this->sms->schoolName(),
                    $e['first_name'],
                    Money::format(Money::toDecimal($owed)),
                    $e['course_name'],
                    (new DateTimeImmutable($item['due_on']))->format('j M'),
                    $payTo === '' ? '' : ' ' . sprintf($payTo, $e['learner_no']),
                );
                $key = sprintf('reminder:%s:%d:%d', $stage, (int) $e['id'], $item['index']);
                if ($this->sms->queue('reminder', (string) $e['phone'], $message, 'enrolment', (int) $e['id'], $key, (int) $e['branch_id']) !== null) {
                    $queued++;
                }
            }
        }
        return $queued;
    }

    /**
     * When each part of the fee falls due and how much should be paid by then.
     * Deposit (index 0) is due on the start date; instalment k is due k months
     * later on the plan's due day (or the start day, capped at 28). A full-payment
     * plan has one item at the start; pay-as-you-go has none.
     *
     * @param array<string, mixed> $e enrolment with plan fields
     * @return list<array{index: int, due_on: string, cumulative: int}>
     */
    public static function schedule(array $e, int $netCents): array
    {
        $start = new DateTimeImmutable((string) $e['starts_on']);
        if (($e['plan_code'] ?? null) === 'full') {
            return [['index' => 0, 'due_on' => $start->format('Y-m-d'), 'cumulative' => $netCents]];
        }
        if (($e['plan_code'] ?? null) !== 'instalments') {
            return [];
        }
        $deposit = (int) Money::toCents($e['deposit'] ?? 0);
        $instalment = (int) Money::toCents($e['instalment_amount'] ?? 0);
        $count = (int) ($e['instalment_count'] ?? 0);
        $day = $e['due_day'] !== null ? (int) $e['due_day'] : min((int) $start->format('j'), 28);
        $items = [];
        if ($deposit > 0) {
            $items[] = ['index' => 0, 'due_on' => $start->format('Y-m-d'), 'cumulative' => min($deposit, $netCents)];
        }
        $firstOfMonth = $start->modify('first day of this month');
        for ($k = 1; $k <= $count; $k++) {
            $month = $firstOfMonth->modify("+{$k} months");
            $items[] = [
                'index' => $k,
                'due_on' => $month->format('Y-m-') . str_pad((string) $day, 2, '0', STR_PAD_LEFT),
                'cumulative' => $k === $count ? $netCents : min($deposit + $k * $instalment, $netCents),
            ];
        }
        return $items;
    }

    /** 'due' from N days before to the due day, 'overdue' from M days after for a week, else null. */
    public static function stage(string $dueOn, string $today, int $daysBefore, int $daysAfter): ?string
    {
        $due = new DateTimeImmutable($dueOn);
        $now = new DateTimeImmutable($today);
        $diff = (int) $due->diff($now)->format('%r%a'); // today - due, in days
        if ($diff <= 0 && $diff >= -$daysBefore) {
            return 'due';
        }
        if ($diff >= $daysAfter && $diff <= $daysAfter + self::OVERDUE_WINDOW_DAYS) {
            return 'overdue';
        }
        return null;
    }

    /** "Pay to Paybill 123456, account %s." with the learner number filled in later. */
    private function payToText(): string
    {
        $c = $this->credentials->current();
        if ($c === null || (int) $c['is_active'] !== 1) {
            return '';
        }
        return $c['shortcode_type_code'] === 'till'
            ? 'Pay to Till ' . $c['till_number'] . '.'
            : 'Pay to Paybill ' . $c['shortcode'] . ', account %s.';
    }
}
