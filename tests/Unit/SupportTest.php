<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\LocalTime;
use App\Support\Money;
use App\Support\Paginator;
use App\Support\PersonName;
use App\Support\Phone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SupportTest extends TestCase
{
    /** @return iterable<string, array{mixed, int|null}> */
    public static function amounts(): iterable
    {
        yield 'plain' => ['12500', 1_250_000];
        yield 'commas' => ['12,500', 1_250_000];
        yield 'one decimal' => ['10.5', 1050];
        yield 'two decimals' => ['10.05', 1005];
        yield 'with currency' => ['KES 300', 30000];
        yield 'int' => [7, 700];
        yield 'negative' => ['-20.10', -2010];
        yield 'three decimals' => ['1.005', null];
        yield 'words' => ['ten', null];
        yield 'empty' => ['', null];
    }

    #[DataProvider('amounts')]
    public function testMoneyParsesToCents(mixed $input, ?int $expected): void
    {
        self::assertSame($expected, Money::toCents($input));
    }

    public function testMoneyRoundTripsAndFormats(): void
    {
        self::assertSame('125.05', Money::toDecimal(12505));
        self::assertSame('-0.50', Money::toDecimal(-50));
        self::assertSame('KES 12,500', Money::format('12500.00'));
        self::assertSame('KES 1,000.50', Money::format('1000.5'));
        self::assertSame('KES 0', Money::format(null));
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function phones(): iterable
    {
        yield 'local' => ['0712345678', '254712345678'];
        yield 'spaced' => ['0712 345 678', '254712345678'];
        yield 'international' => ['+254 712 345 678', '254712345678'];
        yield 'airtel 01' => ['0110123456', '254110123456'];
        yield 'no prefix' => ['712345678', '254712345678'];
        yield 'landline' => ['0201234567', null];
        yield 'short' => ['07123', null];
        yield 'other country' => ['+255712345678', null];
    }

    #[DataProvider('phones')]
    public function testPhoneNormalises(string $input, ?string $expected): void
    {
        self::assertSame($expected, Phone::normalise($input));
    }

    public function testPhoneSearchTermMatchesTheStoredForm(): void
    {
        self::assertSame('254712345', Phone::searchTerm('0712 345'));
        self::assertSame('254712345678', Phone::searchTerm('+254 712-345-678'));
        self::assertSame('2547', Phone::searchTerm('07'));
        self::assertSame('Wanjiru', Phone::searchTerm('Wanjiru'));
        self::assertSame('L-0001', Phone::searchTerm('L-0001'));
    }

    public function testPhoneFormatsForDisplay(): void
    {
        self::assertSame('0712 345 678', Phone::format('254712345678'));
        self::assertSame('', Phone::format(null));
    }

    public function testPersonNameJoinsTheParts(): void
    {
        self::assertSame('Jane Wanjiru Doe', PersonName::full('Jane', 'Wanjiru', 'Doe'));
        self::assertSame('Jane Doe', PersonName::full('Jane', '', 'Doe'));
        self::assertSame('Jane Doe', PersonName::shortFromRow(['first_name' => 'Jane', 'middle_name' => 'W', 'last_name' => 'Doe']));
        self::assertSame('A B C', PersonName::fromRow(['l_first_name' => 'A', 'l_middle_name' => 'B', 'l_last_name' => 'C'], 'l_'));
    }

    public function testPaginator(): void
    {
        $page = new Paginator([1, 2, 3], 53, 2, 25);
        self::assertSame(3, $page->pages);
        self::assertTrue($page->hasPrevious());
        self::assertTrue($page->hasNext());
        self::assertSame(26, $page->from());
        self::assertSame(25, Paginator::offset(2, 25));
        self::assertSame(0, Paginator::offset(0, 25));
    }

    public function testLocalTimeConvertsNairobiToUtc(): void
    {
        $time = new LocalTime('Africa/Nairobi');
        self::assertSame('2026-03-01 06:30:00', $time->toUtc('2026-03-01T09:30'));
        self::assertNull($time->toUtc('2026-02-30 09:30'));
        self::assertNull($time->toUtc('yesterday'));
        self::assertSame(['2026-02-28 21:00:00', '2026-03-02 21:00:00'], $time->dayRangeUtc('2026-03-01', '2026-03-02'));
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-01$/', $time->monthStart());
    }
}
