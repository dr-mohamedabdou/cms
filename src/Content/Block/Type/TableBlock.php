<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A data table. Each line of `rows` is a row and `|` separates its cells;
 * with `header`, the first row holds column headings. Cells take inline markup.
 */
final class TableBlock extends AbstractBlockType
{
    public const int MAX_ROWS = 200;
    public const int MAX_COLUMNS = 20;

    public function name(): string
    {
        return 'table';
    }

    public function attributes(): array
    {
        return [
            self::field('caption', 'text', true, ['max_length' => 255]),
            self::field('header', 'boolean'),
            self::field('rows', 'rich_text', true, ['rows' => 8, 'max_length' => 50000]),
        ];
    }

    public function validate(array $attrs): array
    {
        $rows = is_string($attrs['rows'] ?? null) ? self::rows($attrs['rows']) : [];
        if (count($rows) > self::MAX_ROWS || max(array_map(count(...), $rows ?: [[]])) > self::MAX_COLUMNS) {
            return ['rows' => 'validation.content.table_size'];
        }

        return [];
    }

    /**
     * @return list<list<string>>
     */
    public static function rows(string $text): array
    {
        $rows = [];
        foreach (explode("\n", $text) as $line) {
            if (trim($line) !== '') {
                $rows[] = array_map(trim(...), explode('|', $line));
            }
        }

        return $rows;
    }
}
