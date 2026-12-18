<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\AuditDetails;
use PHPUnit\Framework\TestCase;

final class AuditDetailsTest extends TestCase
{
    private const TZ = 'Africa/Nairobi';

    private static function format(array $details): string
    {
        return AuditDetails::format((string) json_encode($details), self::TZ);
    }

    public function testEmptyDetailsShowNothing(): void
    {
        self::assertSame('', AuditDetails::format(null, self::TZ));
        self::assertSame('', AuditDetails::format('', self::TZ));
        self::assertSame('not json', AuditDetails::format('not json', self::TZ));
    }

    public function testFlatValuesReadAsLabelColonValue(): void
    {
        self::assertSame(
            'Receipt no: RC-0042 · Learner: #7 · Amount: 15000.00',
            self::format(['receipt_no' => 'RC-0042', 'learner_id' => 7, 'amount' => '15000.00']),
        );
        self::assertSame('Name: Wanjiru School', self::format(['name' => 'Wanjiru School']));
    }

    public function testChangedFieldsShowOldToNew(): void
    {
        self::assertSame(
            'Phone: 0712000001 → 0712000002 · Note: hello → blank',
            self::format(['phone' => ['0712000001', '0712000002'], 'note' => ['hello', null]]),
        );
    }

    public function testBooleansAndFlagsReadAsYesNo(): void
    {
        self::assertSame('Marketing opt in: yes', self::format(['marketing_opt_in' => true]));
        self::assertSame('Is active: no → yes', self::format(['is_active' => [0, 1]]));
        self::assertSame('Is active: no', self::format(['is_active' => false]));
    }

    public function testListsJoinWithCommas(): void
    {
        self::assertSame(
            'Added: payments.view, payments.record · Removed: learners.delete',
            self::format(['added' => ['payments.view', 'payments.record'], 'removed' => ['learners.delete']]),
        );
        self::assertSame(
            'Secrets changed: consumer key, passkey',
            self::format(['secrets_changed' => ['consumer_key', 'passkey']]),
        );
    }

    public function testClashMessagesStayReadable(): void
    {
        self::assertSame(
            'Clashes: Jane Doe already has a lesson from 08:00 to 09:00.',
            self::format(['clashes' => ['Jane Doe already has a lesson from 08:00 to 09:00.']]),
        );
    }

    public function testDatesAndTimesShowLocally(): void
    {
        self::assertSame(
            'Starts at: 1 Mar 2026, 09:30 → 1 Mar 2026, 10:30',
            self::format(['starts_at' => ['2026-03-01 06:30:00', '2026-03-01 07:30:00']]),
        );
        self::assertSame('Starts on: 1 Mar 2026', self::format(['starts_on' => '2026-03-01']));
    }

    public function testLessonPlanSummarises(): void
    {
        self::assertSame(
            'Lesson plan: 2 types, 12 lessons',
            self::format(['lesson_plan' => [3 => ['count' => 10, 'minutes' => null], 5 => ['count' => 2, 'minutes' => null]]]),
        );
    }

    public function testSnakeCaseCodesAndLabelsHumanise(): void
    {
        self::assertSame(
            'M-Pesa receipt: QXYZ123 · Environment: sandbox · Type: paybill',
            self::format(['mpesa_receipt' => 'QXYZ123', 'environment' => 'sandbox', 'type' => 'paybill']),
        );
        self::assertSame('Plan: pay as you go', self::format(['plan' => 'pay_as_you_go']));
    }

    public function testNullAndEmptyValuesAreDropped(): void
    {
        self::assertSame('Reason: moved', self::format(['reason' => 'moved', 'note' => null, 'extra' => '']));
    }
}
