<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AuditDetails;
use PHPUnit\Framework\TestCase;

final class AuditDetailsTest extends TestCase
{
    private const TZ = 'Africa/Nairobi';

    /** @return list<array{label: string, was: string|null, now: string}> */
    private static function rows(array $details): array
    {
        return AuditDetails::rows((string) json_encode($details), self::TZ);
    }

    /** @return list<string> "Label: now" or "Label: was -> now" for easy assertions */
    private static function lines(array $details): array
    {
        return array_map(
            static fn (array $r): string => $r['label'] . ': ' . ($r['was'] === null ? $r['now'] : $r['was'] . ' -> ' . $r['now']),
            self::rows($details),
        );
    }

    public function testEmptyDetailsShowNothing(): void
    {
        self::assertSame([], AuditDetails::rows(null, self::TZ));
        self::assertSame([], AuditDetails::rows('', self::TZ));
        self::assertSame([['label' => 'Details', 'was' => null, 'now' => 'not json']], AuditDetails::rows('not json', self::TZ));
    }

    public function testFlatValuesReadAsLabelAndValue(): void
    {
        self::assertSame(
            ['Receipt no: RCT-000084', 'Learner: 264', 'Amount: 8000.00'],
            self::lines(['receipt_no' => 'RCT-000084', 'learner_id' => 264, 'amount' => '8000.00']),
        );
        self::assertSame(['Branch: 10'], self::lines(['branch_id' => 10]));
        self::assertSame(['From application: 12'], self::lines(['from_application' => 12]));
    }

    public function testChangedFieldsGetWasAndNow(): void
    {
        $rows = self::rows(['phone' => ['0712000001', '0712000002'], 'note' => ['hello', null]]);
        self::assertSame(['label' => 'Phone', 'was' => '0712000001', 'now' => '0712000002'], $rows[0]);
        self::assertSame(['label' => 'Note', 'was' => 'hello', 'now' => 'blank'], $rows[1]);
    }

    public function testBooleansAndFlagsReadAsYesNo(): void
    {
        self::assertSame(['Marketing opt in: yes'], self::lines(['marketing_opt_in' => true]));
        self::assertSame(['Is active: no -> yes'], self::lines(['is_active' => [0, 1]]));
        self::assertSame(['Is active: no'], self::lines(['is_active' => false]));
    }

    public function testListsJoinWithCommas(): void
    {
        self::assertSame(
            ['Added: payments.view, payments.record', 'Removed: learners.delete'],
            self::lines(['added' => ['payments.view', 'payments.record'], 'removed' => ['learners.delete']]),
        );
        self::assertSame(
            ['Secrets changed: consumer key, passkey'],
            self::lines(['secrets_changed' => ['consumer_key', 'passkey']]),
        );
    }

    public function testClashMessagesStayReadable(): void
    {
        self::assertSame(
            ['Clashes: Jane Doe already has a lesson from 08:00 to 09:00.'],
            self::lines(['clashes' => ['Jane Doe already has a lesson from 08:00 to 09:00.']]),
        );
    }

    public function testDatesAndTimesShowLocally(): void
    {
        self::assertSame(
            ['Starts at: 1 Mar 2026, 09:30 -> 1 Mar 2026, 10:30'],
            self::lines(['starts_at' => ['2026-03-01 06:30:00', '2026-03-01 07:30:00']]),
        );
        self::assertSame(['Starts on: 1 Mar 2026'], self::lines(['starts_on' => '2026-03-01']));
    }

    public function testLessonPlanSummarises(): void
    {
        self::assertSame(
            ['Lesson plan: 2 types, 12 lessons'],
            self::lines(['lesson_plan' => [3 => ['count' => 10, 'minutes' => null], 5 => ['count' => 2, 'minutes' => null]]]),
        );
    }

    public function testSnakeCaseCodesAndLabelsHumanise(): void
    {
        self::assertSame(
            ['M-Pesa receipt: QXYZ123', 'Environment: sandbox', 'Type: paybill'],
            self::lines(['mpesa_receipt' => 'QXYZ123', 'environment' => 'sandbox', 'type' => 'paybill']),
        );
        self::assertSame(['Plan: pay as you go'], self::lines(['plan' => 'pay_as_you_go']));
        self::assertSame(['STK request: 42'], self::lines(['stk_request_id' => 42]));
    }

    public function testNullAndEmptyValuesAreDropped(): void
    {
        self::assertSame(['Reason: moved'], self::lines(['reason' => 'moved', 'note' => null, 'extra' => '']));
    }
}
