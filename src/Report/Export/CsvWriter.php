<?php

declare(strict_types=1);

namespace Cms\Report\Export;

/**
 * CSV for spreadsheet programs (ADR-036, as ADR-033): UTF-8 with a byte order
 * mark so Arabic opens correctly, and a cell a spreadsheet would run as a
 * formula (starting with =, +, -, @, tab or carriage return) prefixed with
 * an apostrophe.
 *
 * @internal
 */
final class CsvWriter
{
    public const string BOM = "\u{FEFF}";

    private function __construct() {}

    /**
     * @param list<string|int|float|bool|null> $cells
     */
    public static function line(array $cells): string
    {
        $out = [];
        foreach ($cells as $cell) {
            $text = self::cell($cell);
            $out[] = strpbrk($text, ",\"\r\n") === false ? $text : '"' . str_replace('"', '""', $text) . '"';
        }

        return implode(',', $out) . "\r\n";
    }

    public static function cell(string|int|float|bool|null $value): string
    {
        $text = match (true) {
            $value === null => '',
            is_bool($value) => $value ? '1' : '0',
            is_string($value) => $value,
            default => (string) $value,
        };
        if (!is_string($value)) {
            return $text;
        }

        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $text : $text;
    }
}
