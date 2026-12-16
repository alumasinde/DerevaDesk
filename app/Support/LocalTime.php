<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use DateTimeZone;

/** Converts between the school's local time (APP_TIMEZONE) and the UTC the database stores. */
final class LocalTime
{
    public function __construct(private readonly string $timezone = 'Africa/Nairobi')
    {
    }

    public function today(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format('Y-m-d');
    }

    public function nowLocalInput(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->format('Y-m-d\TH:i');
    }

    /** Local "Y-m-d H:i" or "Y-m-d\TH:i" to a UTC DATETIME string; null when invalid. */
    public function toUtc(string $local): ?string
    {
        $local = str_replace('T', ' ', trim($local));
        foreach (['!Y-m-d H:i', '!Y-m-d H:i:s', '!Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $local, new DateTimeZone($this->timezone));
            if ($date !== false && $date->format(substr($format, 1)) === $local) {
                return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
            }
        }
        return null;
    }

    /**
     * UTC bounds [start, end) of local days from $from to $to inclusive.
     *
     * @return array{0: string, 1: string}
     */
    public function dayRangeUtc(string $from, string $to): array
    {
        $tz = new DateTimeZone($this->timezone);
        $utc = new DateTimeZone('UTC');
        $start = (new DateTimeImmutable($from . ' 00:00:00', $tz))->setTimezone($utc);
        $end = (new DateTimeImmutable($to . ' 00:00:00', $tz))->modify('+1 day')->setTimezone($utc);
        return [$start->format('Y-m-d H:i:s'), $end->format('Y-m-d H:i:s')];
    }

    /** UTC DATETIME from the database to a local time in $format. */
    public function fromUtc(string $utc, string $format = 'Y-m-d H:i'): string
    {
        return (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone($this->timezone))->format($format);
    }

    /** UTC DATETIME now, as stored. */
    public function nowUtc(): string
    {
        return gmdate('Y-m-d H:i:s');
    }

    /** Local date $days after $date. */
    public static function addDays(string $date, int $days): string
    {
        return (new DateTimeImmutable($date))->modify(($days >= 0 ? '+' : '') . $days . ' days')->format('Y-m-d');
    }

    /** Seconds the local zone is ahead of UTC now, for grouping UTC times by local day in SQL. */
    public function offsetSeconds(): int
    {
        return (new DateTimeImmutable('now', new DateTimeZone($this->timezone)))->getOffset();
    }

    /** Monday of the week that holds $date. */
    public static function weekStart(string $date): string
    {
        $d = new DateTimeImmutable($date);
        return $d->modify('-' . ((int) $d->format('N') - 1) . ' days')->format('Y-m-d');
    }

    public function monthStart(): string
    {
        return substr($this->today(), 0, 8) . '01';
    }
}
