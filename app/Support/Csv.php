<?php

declare(strict_types=1);

namespace App\Support;

/**
 * CSV files that open cleanly in Excel: UTF-8 with a byte-order mark, CRLF line ends, and any
 * cell that a spreadsheet would run as a formula prefixed with an apostrophe.
 */
final class Csv
{
    private const BOM = "\xEF\xBB\xBF";

    /**
     * @param list<string> $header
     * @param iterable<list<scalar|null>> $rows
     */
    public static function build(array $header, iterable $rows): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('Could not open a buffer for the CSV.');
        }
        fputcsv($out, array_map([self::class, 'cell'], $header), ',', '"', '', "\r\n");
        foreach ($rows as $row) {
            fputcsv($out, array_map([self::class, 'cell'], $row), ',', '"', '', "\r\n");
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return self::BOM . $csv;
    }

    /** Text a spreadsheet won't treat as a formula. Numbers stay numbers. */
    public static function cell(mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            return $value ? 'Yes' : 'No';
        }
        $text = (string) $value;
        if (is_int($value) || is_float($value) || preg_match('/^-?\d+(\.\d+)?$/', $text) === 1) {
            return $text;
        }
        if ($text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'" . $text;
        }
        return $text;
    }

    /** A safe download name: letters, digits, dashes, dots. */
    public static function filename(string $name): string
    {
        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?? 'export';
        return trim($name, '-') . '.csv';
    }
}
