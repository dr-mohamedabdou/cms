<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Conditions on, and an order by, indexed field values (ADR-038), read from
 * content_field_index. Used by the public lists, the plugin API and the
 * content API.
 *
 * A condition is keyed by field key. Its value is a scalar (equal), null
 * (the field has no value), a list (any of up to 50 values), or a map of
 * the operators gte, gt, lte and lt, where "or_none": true also lets items
 * without a value match ("closes after now, or never"). Dates and times are ISO 8601 strings
 * with an offset, or "now". A condition matches when any of a field's
 * values matches. The sort is a field key, with "-" in front for
 * descending; items without a value come last either way.
 */
final readonly class FieldFilter
{
    public const int MAX_CONDITIONS = 10;

    public const int MAX_LIST = 50;

    private const array OPERATORS = ['gte' => '>=', 'gt' => '>', 'lte' => '<=', 'lt' => '<'];

    /**
     * @param list<array{key: string, column: string, sql: string, values: list<string|int|float>, or_none: bool}> $conditions
     * @param array{key: string, column: string, descending: bool}|null $sort
     */
    private function __construct(private array $conditions, private ?array $sort) {}

    public static function none(): self
    {
        return new self([], null);
    }

    /**
     * @param array<array-key, mixed> $where field key => condition
     * @param string|null $sort "key" or "-key", a field key; null for none
     * @param list<FieldDefinition> $fields the fields of the listed types
     *
     * @throws ValidationException
     */
    public static function parse(array $where, ?string $sort, array $fields, \DateTimeImmutable $now, string $prefix = 'where'): self
    {
        $indexed = [];
        foreach ($fields as $field) {
            if ($field->indexed) {
                $indexed[$field->key] = $field;
            }
        }
        $errors = [];
        if (count($where) > self::MAX_CONDITIONS) {
            throw ValidationException::single($prefix, 'validation.content.filter_count');
        }
        $conditions = [];
        foreach ($where as $key => $condition) {
            $path = $prefix . '.' . $key;
            $field = is_string($key) ? ($indexed[$key] ?? null) : null;
            if ($field === null) {
                $errors[$path] = 'validation.content.filter_field';
                continue;
            }
            $column = self::column($field, $condition);
            $parsed = self::condition($condition, $column, $now);
            if ($parsed === null) {
                $errors[$path] = 'validation.content.filter_value';
                continue;
            }
            $conditions[] = ['key' => $field->key, 'column' => $column] + $parsed;
        }
        $order = null;
        if ($sort !== null && $sort !== '') {
            $descending = str_starts_with($sort, '-');
            $key = $descending ? substr($sort, 1) : $sort;
            $field = $indexed[$key] ?? null;
            if ($field === null) {
                $errors['sort'] = 'validation.content.filter_field';
            } else {
                $order = ['key' => $key, 'column' => self::column($field, null), 'descending' => $descending];
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return new self($conditions, $order);
    }

    public function sorts(): bool
    {
        return $this->sort !== null;
    }

    /**
     * SQL for an item table aliased $alias: a join for the sort, the
     * conditions and the order. Bindings follow the order of the pieces.
     *
     * @return array{join: string, join_bindings: list<string|int|float>, where: list<string>, bindings: list<string|int|float>, order: string}
     */
    public function sql(Connection $db, string $alias): array
    {
        $index = $db->quoteTable('content_field_index');
        $where = [];
        $bindings = [];
        foreach ($this->conditions as $condition) {
            if ($condition['sql'] === '') {
                // Index rows exist only for values, so "no value" is the absence of any row.
                $where[] = "NOT EXISTS (SELECT 1 FROM {$index} fx WHERE fx.`content_item_id` = {$alias}.`id` AND fx.`field_key` = ?)";
                $bindings[] = $condition['key'];
                continue;
            }
            $exists = "EXISTS (SELECT 1 FROM {$index} fx WHERE fx.`content_item_id` = {$alias}.`id` AND fx.`field_key` = ? AND " . str_replace('{c}', 'fx.`' . $condition['column'] . '`', $condition['sql']) . ')';
            array_push($bindings, $condition['key'], ...$condition['values']);
            if ($condition['or_none']) {
                $exists = "({$exists} OR NOT EXISTS (SELECT 1 FROM {$index} fn WHERE fn.`content_item_id` = {$alias}.`id` AND fn.`field_key` = ?))";
                $bindings[] = $condition['key'];
            }
            $where[] = $exists;
        }
        if ($this->conditions === [] && $this->sort === null) {
            return ['join' => '', 'join_bindings' => [], 'where' => [], 'bindings' => [], 'order' => ''];
        }
        $join = '';
        $joinBindings = [];
        $order = '';
        if ($this->sort !== null) {
            $join = " LEFT JOIN {$index} fs ON fs.`content_item_id` = {$alias}.`id` AND fs.`field_key` = ? AND fs.`position` = 0";
            $joinBindings[] = $this->sort['key'];
            $column = 'fs.`' . $this->sort['column'] . '`';
            $order = "{$column} IS NULL, {$column} " . ($this->sort['descending'] ? 'DESC' : 'ASC');
        }

        return ['join' => $join, 'join_bindings' => $joinBindings, 'where' => $where, 'bindings' => $bindings, 'order' => $order];
    }

    /**
     * The index column a field's values are kept in: by the core field
     * type, and for a plugin's field type by the kind of the value asked for.
     */
    private static function column(FieldDefinition $field, mixed $condition): string
    {
        return match ($field->type) {
            'date', 'datetime' => 'value_datetime',
            'number', 'boolean' => 'value_number',
            'relation' => 'value_ref_uuid',
            'text', 'select', 'multi_select', 'color', 'textarea', 'link', 'rich_text' => 'value_string',
            default => self::columnOf($condition),
        };
    }

    private static function columnOf(mixed $condition): string
    {
        if (is_array($condition)) {
            unset($condition['or_none']);
        }
        $sample = is_array($condition) ? (array_values($condition)[0] ?? null) : $condition;
        if (is_int($sample) || is_float($sample) || is_bool($sample)) {
            return 'value_number';
        }
        if (is_string($sample) && ($sample === 'now' || preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]|$)/D', $sample) === 1)) {
            return 'value_datetime';
        }

        return 'value_string';
    }

    /**
     * @return array{sql: string, values: list<string|int|float>, or_none: bool}|null
     */
    private static function condition(mixed $condition, string $column, \DateTimeImmutable $now): ?array
    {
        if ($condition === null) {
            return ['sql' => '', 'values' => [], 'or_none' => false];
        }
        if (is_array($condition) && array_is_list($condition)) {
            if ($condition === [] || count($condition) > self::MAX_LIST) {
                return null;
            }
            $values = [];
            foreach ($condition as $value) {
                $value = self::value($value, $column, $now);
                if ($value === null) {
                    return null;
                }
                $values[] = $value;
            }

            return ['sql' => '{c} IN (' . implode(', ', array_fill(0, count($values), '?')) . ')', 'values' => $values, 'or_none' => false];
        }
        if (is_array($condition)) {
            $orNone = $condition['or_none'] ?? false;
            unset($condition['or_none']);
            if (!in_array($orNone, [true, false, '1', '0', 'true', 'false'], true) || $condition === [] || array_diff_key($condition, self::OPERATORS) !== []) {
                return null;
            }
            $sql = [];
            $values = [];
            foreach ($condition as $operator => $value) {
                $value = self::value($value, $column, $now);
                if ($value === null || $column === 'value_ref_uuid') {
                    return null;
                }
                $sql[] = '{c} ' . self::OPERATORS[$operator] . ' ?';
                $values[] = $value;
            }

            return ['sql' => implode(' AND ', $sql), 'values' => $values, 'or_none' => in_array($orNone, [true, '1', 'true'], true)];
        }
        $value = self::value($condition, $column, $now);

        return $value === null ? null : ['sql' => '{c} = ?', 'values' => [$value], 'or_none' => false];
    }

    private static function value(mixed $value, string $column, \DateTimeImmutable $now): string|int|float|null
    {
        return match ($column) {
            'value_number' => is_bool($value) ? (int) $value : (is_int($value) || is_float($value) ? $value : (is_string($value) && is_numeric($value) && preg_match('/^-?\d{1,14}(\.\d{1,6})?$/D', $value) === 1 ? (float) $value : null)),
            'value_datetime' => is_string($value) ? self::datetime($value, $now)?->format('Y-m-d H:i:s.u') : null,
            'value_ref_uuid' => is_string($value) && preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', strtolower($value)) === 1 ? IdGenerator::uuidToBytes(strtolower($value)) : null,
            default => is_string($value) && $value !== '' && mb_strlen($value) <= 191 ? $value : (is_int($value) ? (string) $value : null),
        };
    }

    /**
     * "now", or an ISO 8601 date or date and time; a time without an offset
     * is UTC. Returned in UTC.
     */
    private static function datetime(string $value, \DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $utc = new \DateTimeZone('UTC');
        if ($value === 'now') {
            return $now->setTimezone($utc);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(?:[T ]\d{2}:\d{2}(?::\d{2}(?:\.\d{1,6})?)?(?:Z|[+-]\d{2}:?\d{2})?)?$/D', $value) !== 1) {
            return null;
        }
        try {
            $date = new \DateTimeImmutable(strlen($value) === 10 ? $value . 'T00:00:00' : $value, $utc);
        } catch (\Exception) {
            return null;
        }
        $errors = \DateTimeImmutable::getLastErrors();
        if ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) {
            return null;
        }

        return $date->setTimezone($utc);
    }
}
