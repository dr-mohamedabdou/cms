<?php

declare(strict_types=1);

namespace Cms\Database;

/**
 * Typed access to columns of a fetched row. Fails loudly when the database
 * returns something unexpected instead of silently coercing it.
 */
final class Row
{
    private function __construct() {}

    /**
     * @param array<string, mixed> $row
     */
    public static function string(array $row, string $column): string
    {
        $value = $row[$column] ?? null;
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new \UnexpectedValueException(sprintf('Column "%s" is not a string (%s).', $column, get_debug_type($value)));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function int(array $row, string $column): int
    {
        $value = $row[$column] ?? null;
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }

        throw new \UnexpectedValueException(sprintf('Column "%s" is not an integer (%s).', $column, get_debug_type($value)));
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableString(array $row, string $column): ?string
    {
        return ($row[$column] ?? null) === null ? null : self::string($row, $column);
    }

    /**
     * @param array<string, mixed> $row
     */
    public static function nullableInt(array $row, string $column): ?int
    {
        return ($row[$column] ?? null) === null ? null : self::int($row, $column);
    }

    /**
     * TINYINT(1) columns.
     *
     * @param array<string, mixed> $row
     */
    public static function bool(array $row, string $column): bool
    {
        return self::int($row, $column) !== 0;
    }

    public static function scalarInt(mixed $value): int
    {
        return self::int(['value' => $value], 'value');
    }
}
