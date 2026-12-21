<?php

declare(strict_types=1);

namespace CmsForms;

/**
 * CSV for spreadsheet programs (ADR-033): UTF-8 with a byte order mark so
 * Arabic is read correctly, and cells that a spreadsheet would run as a
 * formula (starting with =, +, -, @, tab or carriage return) prefixed with
 * an apostrophe.
 */
final class Csv
{
    private const string BOM = "\u{FEFF}";

    private function __construct() {}

    /**
     * @param list<list<string>> $rows the first row is the header
     */
    public static function write(array $rows): string
    {
        $out = fopen('php://temp', 'r+');
        if ($out === false) {
            throw new \RuntimeException('Cannot open a temporary stream.');
        }
        foreach ($rows as $row) {
            fputcsv($out, array_map(self::cell(...), $row), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);

        return self::BOM . $csv;
    }

    public static function cell(string $value): string
    {
        return $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $value : $value;
    }

    /**
     * The rows of a form's export: the time, the language, then each field
     * of the form (and any key a submission holds that the form no longer
     * has), with checkbox choices joined by "; ".
     *
     * @param list<array<string, mixed>> $fields
     * @param list<array{uuid: string, language: string, data: array<string, mixed>, created_at: string}> $submissions
     * @param array{time: string, language: string} $headings
     *
     * @return list<list<string>>
     */
    public static function rows(array $fields, array $submissions, array $headings): array
    {
        $columns = [];
        foreach ($fields as $field) {
            if (($field['type'] ?? '') !== 'paragraph' && is_string($field['key'] ?? null)) {
                $columns[$field['key']] = is_string($field['label'] ?? null) ? $field['label'] : $field['key'];
            }
        }
        foreach ($submissions as $submission) {
            foreach (array_keys($submission['data']) as $key) {
                $columns[$key] ??= $key;
            }
        }
        $rows = [[$headings['time'], $headings['language'], ...array_values($columns)]];
        foreach ($submissions as $submission) {
            $row = [$submission['created_at'] . ' UTC', $submission['language']];
            foreach (array_keys($columns) as $key) {
                $row[] = self::text($submission['data'][$key] ?? '');
            }
            $rows[] = $row;
        }

        return $rows;
    }

    public static function text(mixed $value): string
    {
        if (is_array($value)) {
            return implode('; ', array_map(static fn(mixed $v): string => is_scalar($v) ? (string) $v : '', $value));
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
