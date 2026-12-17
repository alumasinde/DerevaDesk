<?php

declare(strict_types=1);

namespace App\Services;

use App\Core\Auth;
use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Mpesa\PlatformMpesa;
use App\Repositories\InvoiceRepository;
use App\Repositories\LookupRepository;
use App\Repositories\SchoolRepository;
use App\Support\LocalTime;
use App\Support\Money;
use DateTimeImmutable;

/**
 * Subscription billing (docs/14-self-serve-and-billing.md). Each invoice covers one month of
 * service starting the day after the school is covered to (the trial end, then each paid
 * period). It charges the plan price for every branch, the school's SMS at cost plus the
 * margin in .env, less any SMS credit. Paying it moves the school's paid_until; an invoice
 * left unpaid past the grace days suspends the school until it is paid.
 */
final class BillingService
{
    public function __construct(
        private readonly InvoiceRepository $invoices,
        private readonly SchoolRepository $schools,
        private readonly LookupRepository $lookups,
        private readonly SmsService $sms,
        private readonly TenantContext $tenant,
        private readonly Database $db,
        private readonly Config $config,
        private readonly AuditService $audit,
        private readonly Auth $auth,
        private readonly LocalTime $time,
        private readonly PlatformMpesa $platformMpesa,
    ) {
    }

    public function today(): string
    {
        return $this->time->today();
    }

    public function graceDays(): int
    {
        return max(0, $this->config->int('BILLING_GRACE_DAYS', 7));
    }

    /** The last day of one month of service from $start (31 Jan runs to 27 Feb, 28 Feb to 27 Mar). */
    public static function periodEnd(string $start): string
    {
        $date = new DateTimeImmutable($start);
        [$y, $m, $d] = [(int) $date->format('Y'), (int) $date->format('n'), (int) $date->format('j')];
        $next = (new DateTimeImmutable(sprintf('%04d-%02d-01', $y, $m)))->modify('+1 month');
        $day = min($d, (int) $next->format('t'));
        return $next->setDate((int) $next->format('Y'), (int) $next->format('n'), $day)->modify('-1 day')->format('Y-m-d');
    }

    /** The day the school is paid or on trial to. @param array<string, mixed> $school */
    public static function coveredUntil(array $school): string
    {
        foreach (['paid_until', 'trial_ends_on'] as $column) {
            if (!empty($school[$column])) {
                return (string) $school[$column];
            }
        }
        return substr((string) $school['created_at'], 0, 10);
    }

    // ---- The billing job ----------------------------------------------------------------

    /** Issues the next invoice to every working school whose cover ends within the notice days. */
    public function issueDue(?string $today = null): int
    {
        $today ??= $this->today();
        $ahead = max(0, $this->config->int('BILLING_INVOICE_DAYS_AHEAD', 7));
        $horizon = (new DateTimeImmutable($today))->modify("+{$ahead} days")->format('Y-m-d');
        $issued = 0;
        foreach ($this->schools->workingAcrossSchoolsForJobs() as $school) {
            if ($school['plan_id'] === null) {
                continue;
            }
            $covered = self::coveredUntil($school);
            if ($covered > $horizon) {
                continue;
            }
            $start = (new DateTimeImmutable($covered))->modify('+1 day')->format('Y-m-d');
            if ($this->invoices->periodBilledAcrossSchools((int) $school['id'], $start)) {
                continue;
            }
            $this->issue($school, $start, null);
            $issued++;
        }
        return $issued;
    }

    /** Reminds once on the due day (or later, if the job was down) about each open invoice. */
    public function remindDue(?string $today = null): int
    {
        $today ??= $this->today();
        $sent = 0;
        foreach ($this->invoices->openDueByAcrossSchools($today) as $invoice) {
            if (!in_array($invoice['school_status_code'], ['trial', 'active'], true)) {
                continue;
            }
            $last = (new DateTimeImmutable((string) $invoice['due_on']))->modify('+' . $this->graceDays() . ' days')->format('j M Y');
            $message = sprintf(
                '%s: invoice %s for %s was due on %s. Pay by %s to keep using %s. %s',
                $this->appName(),
                $invoice['invoice_no'],
                Money::format(Money::toDecimal($this->balanceCents($invoice))),
                (new DateTimeImmutable((string) $invoice['due_on']))->format('j M Y'),
                $last,
                $this->appName(),
                $this->howToPay((string) $invoice['invoice_no']),
            );
            if ($this->notify((int) $invoice['school_id'], $message, 'invoice-due:' . $invoice['id'], (int) $invoice['id']) !== null) {
                $sent++;
            }
        }
        return $sent;
    }

    /** Suspends schools with an invoice still open more than the grace days after it was due. */
    public function suspendOverdue(?string $today = null): int
    {
        $today ??= $this->today();
        $cutoff = (new DateTimeImmutable($today))->modify('-' . ($this->graceDays() + 1) . ' days')->format('Y-m-d');
        $suspended = [];
        foreach ($this->invoices->openDueByAcrossSchools($cutoff) as $invoice) {
            $schoolId = (int) $invoice['school_id'];
            if (isset($suspended[$schoolId]) || !in_array($invoice['school_status_code'], ['trial', 'active'], true)) {
                continue;
            }
            $this->suspend($schoolId, 'Invoice ' . $invoice['invoice_no'] . ' is unpaid.', true, null);
            $this->notify($schoolId, sprintf(
                '%s: your account is paused because invoice %s for %s is unpaid. Pay it to open the app again. %s',
                $this->appName(),
                $invoice['invoice_no'],
                Money::format(Money::toDecimal($this->balanceCents($invoice))),
                $this->howToPay((string) $invoice['invoice_no']),
            ), 'suspended:' . $invoice['id'], (int) $invoice['id']);
            $suspended[$schoolId] = true;
        }
        return count($suspended);
    }

    // ---- Invoices ---------------------------------------------------------------------------

    /**
     * Issues the invoice for the month of service starting $periodStart.
     *
     * @param array<string, mixed> $school a row from SchoolRepository (with plan columns)
     */
    public function issue(array $school, string $periodStart, ?int $userId): int
    {
        return $this->db->transaction(function () use ($school, $periodStart, $userId): int {
            $schoolId = (int) $school['id'];
            $usage = $this->schools->usageAcrossSchools($schoolId);
            $branches = max(1, $usage['branches']);
            $priceCents = (int) Money::toCents($school['price_per_branch'] ?? '0');
            $subscription = $priceCents * $branches;

            $smsTo = gmdate('Y-m-d H:i:s');
            $smsFrom = $this->invoices->lastSmsToAcrossSchools($schoolId) ?? (string) $school['created_at'];
            $smsCost = (int) Money::toCents($this->invoices->smsCostAcrossSchools($schoolId, $smsFrom, $smsTo));
            $margin = max(0, $this->config->int('BILLING_SMS_MARGIN_PERCENT', 20));
            $smsCharge = (int) round($smsCost * (100 + $margin) / 100);
            $credit = max(0, (int) Money::toCents($this->invoices->creditBalanceAcrossSchools($schoolId)));
            $creditUsed = min($credit, $smsCharge);
            $accountCredit = max(0, (int) Money::toCents($this->invoices->accountCreditBalanceAcrossSchools($schoolId)));
            $accountUsed = min($accountCredit, $subscription + $smsCharge - $creditUsed);
            $total = $subscription + $smsCharge - $creditUsed - $accountUsed;

            $today = $this->today();
            $periodEnd = self::periodEnd($periodStart);
            $id = $this->invoices->create([
                'school_id' => $schoolId,
                'plan_id' => (int) $school['plan_id'],
                'invoice_status_id' => $this->lookups->idFor('invoice_statuses', $total > 0 ? 'open' : 'paid'),
                'period_start' => $periodStart,
                'period_end' => $periodEnd,
                'branch_count' => $branches,
                'sms_from' => $smsFrom,
                'sms_to' => $smsTo,
                'total' => Money::toDecimal($total),
                'issued_at' => $smsTo,
                'due_on' => max($periodStart, $today),
                'paid_at' => $total > 0 ? null : $smsTo,
                'issued_by_user_id' => $userId,
            ]);
            $number = $this->invoiceNumber($id);
            $this->invoices->updateAcrossSchools($id, ['invoice_no' => $number]);

            $from = (new DateTimeImmutable($periodStart))->format('j M Y');
            $to = (new DateTimeImmutable($periodEnd))->format('j M Y');
            $this->line($id, 'subscription', sprintf('%s plan, %s to %s, %d %s', $school['plan_name'], $from, $to, $branches, $branches === 1 ? 'branch' : 'branches'), (string) $branches, Money::toDecimal($priceCents), $subscription);
            if ($smsCharge > 0) {
                $count = $this->invoices->smsCountAcrossSchools($schoolId, $smsFrom, $smsTo);
                $this->line($id, 'sms', sprintf('SMS sent: %d %s at cost plus %d%%', $count, $count === 1 ? 'part' : 'parts', $margin), '1', Money::toDecimal($smsCharge), $smsCharge);
            }
            if ($creditUsed > 0) {
                $this->line($id, 'sms_credit', 'SMS credit used', '1', Money::toDecimal(-$creditUsed), -$creditUsed);
                $this->invoices->addCredit([
                    'school_id' => $schoolId, 'amount' => Money::toDecimal(-$creditUsed),
                    'reason' => 'Used on invoice ' . $number, 'invoice_id' => $id, 'created_by_user_id' => $userId,
                ]);
            }
            if ($accountUsed > 0) {
                $this->useAccountCredit($id, $schoolId, $number, $accountUsed, $userId);
            }
            $this->audit->record('issue', 'invoice', $id, ['invoice_no' => $number, 'total' => Money::toDecimal($total), 'period_start' => $periodStart], $schoolId, $userId);

            if ($total <= 0) {
                $this->markCovered($schoolId, $periodEnd);
            } else {
                $this->notify($schoolId, sprintf(
                    '%s: invoice %s for %s covers %s to %s and is due on %s. %s',
                    $this->appName(),
                    $number,
                    Money::format(Money::toDecimal($total)),
                    $from,
                    $to,
                    (new DateTimeImmutable(max($periodStart, $today)))->format('j M Y'),
                    $this->howToPay($number),
                ), 'invoice:' . $id, $id);
            }
            return $id;
        });
    }

    /** Platform staff issuing the next invoice now instead of waiting for the job. */
    public function issueNow(int $schoolId): int
    {
        $this->auth->require('platform.invoices.issue');
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        if ($school['plan_id'] === null) {
            throw new ValidationException(['_form' => 'Give the school a plan first.']);
        }
        $start = (new DateTimeImmutable(self::coveredUntil($school)))->modify('+1 day')->format('Y-m-d');
        if ($this->invoices->periodBilledAcrossSchools($schoolId, $start)) {
            throw new ValidationException(['_form' => 'The next period already has an invoice.']);
        }
        return $this->issue($school, $start, $this->auth->id());
    }

    /**
     * Records money against an invoice (amount in cents). A full payment moves the school's
     * cover to the end of the period and reopens a school the billing job suspended.
     */
    public function recordPayment(int $invoiceId, int $cents, string $method, ?string $receipt, ?string $reference, ?string $note, ?int $callbackId, ?int $userId, ?string $paidAt = null): int
    {
        return $this->db->transaction(function () use ($invoiceId, $cents, $method, $receipt, $reference, $note, $callbackId, $userId, $paidAt): int {
            $invoice = $this->invoices->findAcrossSchools($invoiceId) ?? throw HttpException::notFound();
            if ($invoice['status_code'] === 'void') {
                throw new ValidationException(['_form' => 'That invoice is void.']);
            }
            $paymentId = $this->invoices->addPayment([
                'invoice_id' => $invoiceId,
                'school_id' => (int) $invoice['school_id'],
                'amount' => Money::toDecimal($cents),
                'payment_method_id' => $this->lookups->idFor('payment_methods', $method),
                'mpesa_receipt' => $receipt,
                'reference' => $reference,
                'note' => $note,
                'billing_callback_id' => $callbackId,
                'paid_at' => $paidAt ?? gmdate('Y-m-d H:i:s'),
                'recorded_by_user_id' => $userId,
            ]);
            $schoolId = (int) $invoice['school_id'];
            $before = (int) Money::toCents($invoice['amount_paid']);
            $total = (int) Money::toCents($invoice['total']);
            $paid = $before + $cents;
            $values = ['amount_paid' => Money::toDecimal($paid)];
            if ($invoice['status_code'] === 'open' && $paid >= $total) {
                $values += ['invoice_status_id' => $this->lookups->idFor('invoice_statuses', 'paid'), 'paid_at' => gmdate('Y-m-d H:i:s')];
            }
            // Money beyond what the invoice still owed is the school's, kept as credit
            // for its next invoices (docs/14#overpayments).
            $extra = $paid - max($before, $total);
            $extra = min($cents, max(0, $extra));
            $this->invoices->updateAcrossSchools($invoiceId, $values);
            $this->audit->record('record_payment', 'invoice', $invoiceId, [
                'amount' => Money::toDecimal($cents), 'method' => $method, 'receipt' => $receipt, 'payment_id' => $paymentId,
            ] + ($extra > 0 ? ['to_credit' => Money::toDecimal($extra)] : []), $schoolId, $userId);
            if ($extra > 0) {
                $this->invoices->addAccountCredit([
                    'school_id' => $schoolId, 'amount' => Money::toDecimal($extra),
                    'reason' => 'Paid more than invoice ' . $invoice['invoice_no'], 'invoice_id' => $invoiceId,
                    'invoice_payment_id' => $paymentId, 'created_by_user_id' => $userId,
                ]);
            }
            if (isset($values['paid_at'])) {
                $this->markCovered($schoolId, (string) $invoice['period_end']);
            }
            if ($extra > 0) {
                $this->applyAccountCredit($schoolId, $userId);
            }
            return $paymentId;
        });
    }

    /** Platform staff recording money that came another way (cash, bank, M-Pesa by hand). @param array<string, mixed> $input */
    public function recordManualPayment(int $invoiceId, array $input): int
    {
        $this->auth->require('platform.invoices.record_payment');
        $invoice = $this->invoices->findAcrossSchools($invoiceId) ?? throw HttpException::notFound();
        $v = new \App\Support\Validator($input);
        $methods = ['cash', 'bank', 'mpesa_paybill', 'mpesa_till'];
        $methodIds = array_map(fn (string $c): int => $this->lookups->idFor('payment_methods', $c), $methods);
        $methodId = $v->choice('payment_method_id', 'how it was paid', $methodIds);
        $cents = $v->money('amount', 'the amount', true, 100);
        $reference = $v->text('reference', 'a reference', false, 100);
        $note = $v->text('note', 'a note', false, 255);
        $receipt = null;
        $method = $methodId === null ? null : $methods[array_search($methodId, $methodIds, true)];
        if ($method !== null && str_starts_with($method, 'mpesa') && $reference !== null) {
            $receipt = strtoupper((string) preg_replace('/\s+/', '', $reference));
            if (!preg_match('/^[A-Z0-9]{8,20}$/', $receipt)) {
                $v->error('reference', 'An M-Pesa receipt is 10 letters and digits, like SLK4H2Y8ZQ.');
            } elseif ($this->invoices->receiptUsedAcrossSchools($receipt)) {
                $v->error('reference', 'That M-Pesa receipt is already recorded.');
            }
        }
        if ($invoice['status_code'] !== 'open') {
            $v->error('_form', 'Only an open invoice takes payments.');
        }
        $v->throwIfFailed();
        return $this->recordPayment($invoiceId, (int) $cents, (string) $method, $receipt, $reference, $note, null, $this->auth->id());
    }

    /** Cancels an open invoice with nothing paid on it; any SMS credit it used goes back. The job bills the period again. */
    public function void(int $invoiceId, string $reason): void
    {
        $this->auth->require('platform.invoices.void');
        $invoice = $this->invoices->findAcrossSchools($invoiceId) ?? throw HttpException::notFound();
        $reason = trim($reason);
        if ($reason === '') {
            throw new ValidationException(['reason' => 'Say why the invoice is void.']);
        }
        if ($invoice['status_code'] !== 'open' || (int) Money::toCents($invoice['amount_paid']) > 0) {
            throw new ValidationException(['_form' => 'Only an open invoice with nothing paid on it can be voided.']);
        }
        $this->db->transaction(fn () => $this->voidInvoice($invoice, $reason, $this->auth->id()));
    }

    /**
     * Voids the school's open, unpaid invoices for periods that start on or before $coveredTo,
     * after the trial was moved past them: those months are now free, and left open they would
     * suspend the school again. An invoice with money on it stays for staff to settle.
     *
     * @return int how many were voided
     */
    public function voidUncoveredPeriods(int $schoolId, string $coveredTo, string $reason, ?int $userId): int
    {
        $voided = 0;
        foreach ($this->invoices->openForSchoolAcrossSchools($schoolId) as $open) {
            if ((string) $open['period_start'] > $coveredTo || (int) Money::toCents($open['amount_paid']) > 0) {
                continue;
            }
            $this->voidInvoice($open, $reason, $userId);
            $voided++;
        }
        return $voided;
    }

    /** @param array<string, mixed> $invoice */
    private function voidInvoice(array $invoice, string $reason, ?int $userId): void
    {
        $invoiceId = (int) $invoice['id'];
        $this->invoices->updateAcrossSchools($invoiceId, [
            'invoice_status_id' => $this->lookups->idFor('invoice_statuses', 'void'),
            'voided_at' => gmdate('Y-m-d H:i:s'),
            'void_reason' => mb_substr($reason, 0, 255),
            'voided_by_user_id' => $userId,
        ]);
        foreach ($this->invoices->lines($invoiceId) as $line) {
            if ($line['type_code'] === 'sms_credit') {
                $this->invoices->addCredit([
                    'school_id' => (int) $invoice['school_id'], 'amount' => Money::toDecimal(-(int) Money::toCents($line['amount'])),
                    'reason' => 'Returned from void invoice ' . $invoice['invoice_no'], 'invoice_id' => $invoiceId, 'created_by_user_id' => $userId,
                ]);
            }
            if ($line['type_code'] === 'account_credit') {
                $this->invoices->addAccountCredit([
                    'school_id' => (int) $invoice['school_id'], 'amount' => Money::toDecimal(-(int) Money::toCents($line['amount'])),
                    'reason' => 'Returned from void invoice ' . $invoice['invoice_no'], 'invoice_id' => $invoiceId, 'created_by_user_id' => $userId,
                ]);
            }
        }
        $this->audit->record('void', 'invoice', $invoiceId, ['invoice_no' => $invoice['invoice_no'], 'reason' => $reason], (int) $invoice['school_id'], $userId);
    }

    // ---- School status ---------------------------------------------------------------------

    public function suspend(int $schoolId, string $reason, bool $byBilling, ?int $userId): void
    {
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
            'school_status_id' => $this->lookups->idFor('school_statuses', 'suspended'),
            'suspended_at' => gmdate('Y-m-d H:i:s'),
            'suspension_reason' => mb_substr($reason, 0, 255),
            'suspended_by_billing' => $byBilling ? 1 : 0,
        ]);
        $this->audit->record('suspend', 'school', $schoolId, ['reason' => $reason, 'by_billing' => $byBilling], $schoolId, $userId);
    }

    public function reactivate(int $schoolId, ?int $userId, string $why): void
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $onTrial = empty($school['paid_until']) && !empty($school['trial_ends_on']) && $school['trial_ends_on'] >= $this->today();
        $this->schools->updateAcrossSchoolsForPlatform($schoolId, [
            'school_status_id' => $this->lookups->idFor('school_statuses', $onTrial ? 'trial' : 'active'),
            'suspended_at' => null,
            'suspension_reason' => null,
            'suspended_by_billing' => 0,
        ]);
        $this->audit->record('reactivate', 'school', $schoolId, ['why' => $why], $schoolId, $userId);
    }

    /** After a paid invoice: cover to the period end; a trial becomes active; a billing suspension lifts once nothing is overdue. */
    private function markCovered(int $schoolId, string $periodEnd): void
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $values = [];
        if (empty($school['paid_until']) || $school['paid_until'] < $periodEnd) {
            $values['paid_until'] = $periodEnd;
        }
        if ($school['status_code'] === 'trial') {
            $values['school_status_id'] = $this->lookups->idFor('school_statuses', 'active');
        }
        if ($values !== []) {
            $this->schools->updateAcrossSchoolsForPlatform($schoolId, $values);
        }
        if ($school['status_code'] === 'suspended' && (int) $school['suspended_by_billing'] === 1) {
            $cutoff = (new DateTimeImmutable($this->today()))->modify('-' . ($this->graceDays() + 1) . ' days')->format('Y-m-d');
            $stillOverdue = array_filter($this->invoices->openForSchoolAcrossSchools($schoolId), static fn (array $i): bool => $i['due_on'] <= $cutoff);
            if ($stillOverdue === []) {
                $this->schools->updateAcrossSchoolsForPlatform($schoolId, ['paid_until' => $values['paid_until'] ?? $school['paid_until']]);
                $this->reactivate($schoolId, null, 'paid');
            }
        }
    }

    // ---- Credit from overpayments ---------------------------------------------------------

    /**
     * Takes the school's credit off its open invoices, oldest first, so money paid ahead
     * settles a bill that is already out. What is left waits for the next invoice.
     */
    private function applyAccountCredit(int $schoolId, ?int $userId): void
    {
        $credit = (int) Money::toCents($this->invoices->accountCreditBalanceAcrossSchools($schoolId));
        foreach ($this->invoices->openForSchoolAcrossSchools($schoolId) as $open) {
            if ($credit <= 0) {
                return;
            }
            $owed = $this->balanceCents($open);
            if ($owed <= 0) {
                continue;
            }
            $use = min($credit, $owed);
            $credit -= $use;
            $total = (int) Money::toCents($open['total']) - $use;
            $values = ['total' => Money::toDecimal($total)];
            if ((int) Money::toCents($open['amount_paid']) >= $total) {
                $values += ['invoice_status_id' => $this->lookups->idFor('invoice_statuses', 'paid'), 'paid_at' => gmdate('Y-m-d H:i:s')];
            }
            $this->invoices->updateAcrossSchools((int) $open['id'], $values);
            $this->useAccountCredit((int) $open['id'], $schoolId, (string) $open['invoice_no'], $use, $userId);
            if (isset($values['paid_at'])) {
                $this->markCovered($schoolId, (string) $open['period_end']);
            }
        }
    }

    /** A credit line on the invoice and the matching take from the school's credit. */
    private function useAccountCredit(int $invoiceId, int $schoolId, string $invoiceNo, int $cents, ?int $userId): void
    {
        $this->line($invoiceId, 'account_credit', 'Credit from an earlier overpayment', '1', Money::toDecimal(-$cents), -$cents);
        $this->invoices->addAccountCredit([
            'school_id' => $schoolId, 'amount' => Money::toDecimal(-$cents),
            'reason' => 'Used on invoice ' . $invoiceNo, 'invoice_id' => $invoiceId, 'created_by_user_id' => $userId,
        ]);
        $this->audit->record('use_credit', 'invoice', $invoiceId, ['invoice_no' => $invoiceNo, 'amount' => Money::toDecimal($cents)], $schoolId, $userId);
    }

    // ---- SMS credit ------------------------------------------------------------------------

    /** @param array<string, mixed> $input amount (may be negative), reason */
    public function adjustCredit(int $schoolId, array $input): void
    {
        $this->auth->require('platform.sms_credit.adjust');
        $this->schools->findByIdAcrossSchoolsForPlatform($schoolId) ?? throw HttpException::notFound();
        $v = new \App\Support\Validator($input);
        $raw = $v->raw('amount');
        $negative = str_starts_with($raw, '-');
        if ($negative) {
            $cents = Money::toCents(ltrim($raw, '-'));
            if ($cents === null || $cents < 100) {
                $v->error('amount', 'Enter an amount like 500 or -500.');
            }
        } else {
            $cents = $v->money('amount', 'an amount', true, 100);
        }
        $reason = $v->text('reason', 'a reason', true, 255);
        $v->throwIfFailed();
        $amount = $negative ? -(int) $cents : (int) $cents;
        if ($amount < 0 && (int) Money::toCents($this->invoices->creditBalanceAcrossSchools($schoolId)) + $amount < 0) {
            throw new ValidationException(['amount' => 'That would take the SMS credit below zero.']);
        }
        $this->invoices->addCredit(['school_id' => $schoolId, 'amount' => Money::toDecimal($amount), 'reason' => $reason, 'created_by_user_id' => $this->auth->id()]);
        $this->audit->record('adjust_credit', 'school', $schoolId, ['amount' => Money::toDecimal($amount), 'reason' => $reason], $schoolId);
    }

    // ---- Helpers ---------------------------------------------------------------------------

    /** @param array<string, mixed> $invoice */
    public function balanceCents(array $invoice): int
    {
        return max(0, (int) Money::toCents($invoice['total']) - (int) Money::toCents($invoice['amount_paid']));
    }

    public function invoiceNumber(int $id): string
    {
        $prefix = strtoupper((string) preg_replace('/[^A-Za-z]/', '', $this->config->string('BILLING_INVOICE_PREFIX', 'INV')));
        return mb_substr($prefix, 0, 4) . str_pad((string) $id, 6, '0', STR_PAD_LEFT);
    }

    private function line(int $invoiceId, string $type, string $description, string $quantity, string $unitPrice, int $amountCents): void
    {
        $this->invoices->addLine([
            'invoice_id' => $invoiceId,
            'invoice_line_type_id' => $this->lookups->idFor('invoice_line_types', $type),
            'description' => mb_substr($description, 0, 255),
            'quantity' => $quantity,
            'unit_price' => $unitPrice,
            'amount' => Money::toDecimal($amountCents),
        ]);
    }

    private function appName(): string
    {
        return (string) $this->config->identity()['name'];
    }

    private function howToPay(string $invoiceNo): string
    {
        $payTo = $this->platformMpesa->payTo();
        if ($payTo === null) {
            return 'Pay from Subscription in the app.';
        }
        return $payTo['type'] === 'till'
            ? "Pay with M-Pesa Till {$payTo['number']}, or from Subscription in the app."
            : "Pay with M-Pesa Paybill {$payTo['number']}, account {$invoiceNo}, or from Subscription in the app.";
    }

    /** Queues a billing SMS to the school's phone (or its owner's) in that school's SMS log. */
    private function notify(int $schoolId, string $message, string $dedupeKey, int $invoiceId): ?int
    {
        $school = $this->schools->findByIdAcrossSchoolsForPlatform($schoolId);
        if ($school === null) {
            return null;
        }
        $phone = $school['phone'] ?? null;
        if ($phone === null || $phone === '') {
            $phone = $this->schools->ownerAcrossSchools($schoolId)['phone'] ?? null;
        }
        if ($phone === null) {
            return null;
        }
        $previous = $this->tenant->has() ? $this->tenant->school() : null;
        $this->tenant->set($school);
        try {
            return $this->sms->queue('billing', (string) $phone, $message, 'invoice', $invoiceId, $dedupeKey);
        } finally {
            $previous === null ? $this->tenant->clear() : $this->tenant->set($previous);
        }
    }
}
