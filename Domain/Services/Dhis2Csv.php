<?php

declare(strict_types=1);

namespace Plugins\Hospital\Domain\Services;

/**
 * The return as a spreadsheet a records officer can carry to a district office.
 *
 * UTF-8 with a byte-order mark, so Excel opens Luganda and English names
 * correctly. RFC 4180 quoting, CRLF line endings.
 *
 * TEXT THAT LOOKS LIKE A FORMULA IS DISARMED. A label beginning with = + - @
 * would be evaluated as a formula by a spreadsheet, so it is prefixed with an
 * apostrophe. Numbers are never touched.
 */
final class Dhis2Csv
{
    private const string BOM = "\xEF\xBB\xBF";

    /**
     * @param list<list<int|string|null>> $rows  the first row is the header
     */
    public static function render(array $rows): string
    {
        $lines = array_map(
            static fn(array $row): string => implode(',', array_map(self::cell(...), $row)),
            $rows,
        );

        return self::BOM . implode("\r\n", $lines) . "\r\n";
    }

    public static function cell(int|string|null $value): string
    {
        if ($value === null) {
            return '';
        }

        if (\is_int($value)) {
            return (string) $value;
        }

        $text = $value;

        if ($text !== '' && \in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            $text = "'" . $text;
        }

        return '"' . str_replace('"', '""', $text) . '"';
    }
}
