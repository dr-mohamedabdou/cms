<?php

declare(strict_types=1);

namespace Cms\Admin\Content;

use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Field\FieldDefinitions;
use Cms\Content\Field\Type\DateTimeField;
use Cms\Contracts\Content\FieldDefinition;

/**
 * Converts stored field and block values into the shape the edit form
 * posts, so the editor can show stored and submitted values the same way.
 *
 * @internal
 */
final readonly class FormValues
{
    public function __construct(private BlockTypeRegistry $blocks) {}

    /**
     * @param list<FieldDefinition> $fields
     * @param array<mixed> $values
     *
     * @return array<string, mixed>
     */
    public function fields(array $fields, array $values, \DateTimeZone $timezone): array
    {
        $form = [];
        foreach ($fields as $field) {
            $form[$field->key] = $this->value($field, $values[$field->key] ?? null, $timezone);
        }

        return $form;
    }

    /**
     * @param array<mixed> $blocks
     *
     * @return list<array<string, mixed>>
     */
    public function blocks(array $blocks, \DateTimeZone $timezone): array
    {
        $form = [];
        foreach ($blocks as $block) {
            if (!is_array($block) || !is_string($block['type'] ?? null) || !$this->blocks->has($block['type'])) {
                continue;
            }
            $type = $this->blocks->get($block['type']);
            $form[] = [
                'type' => $block['type'],
                'attrs' => $this->fields($type->attributes(), is_array($block['attrs'] ?? null) ? $block['attrs'] : [], $timezone),
                'children' => $this->blocks(is_array($block['children'] ?? null) ? $block['children'] : [], $timezone),
            ];
        }

        return $form;
    }

    private function value(FieldDefinition $field, mixed $value, \DateTimeZone $timezone): mixed
    {
        return match ($field->type) {
            'boolean' => $value === true ? '1' : '',
            'number' => is_int($value) ? (string) $value : (is_float($value) ? rtrim(rtrim(number_format($value, 6, '.', ''), '0'), '.') : ''),
            'datetime' => self::localDateTime($value, $timezone),
            'link' => is_array($value) ? ['url' => is_string($value['url'] ?? null) ? $value['url'] : '', 'text' => is_string($value['text'] ?? null) ? $value['text'] : ''] : ['url' => '', 'text' => ''],
            'relation', 'multi_select' => is_array($value) ? array_values(array_filter($value, 'is_string')) : [],
            'gallery' => is_array($value) ? implode("\n", array_filter($value, 'is_string')) : (is_string($value) ? $value : ''),
            'group' => $this->fields(FieldDefinitions::nested($field->config), is_array($value) ? $value : [], $timezone),
            'repeater' => array_map(
                fn(mixed $row): array => $this->fields(FieldDefinitions::nested($field->config), is_array($row) ? $row : [], $timezone),
                is_array($value) ? array_values($value) : [],
            ),
            default => is_string($value) ? $value : (is_int($value) || is_float($value) ? (string) $value : ''),
        };
    }

    private static function localDateTime(mixed $value, \DateTimeZone $timezone): string
    {
        if (!is_string($value)) {
            return '';
        }
        $moment = \DateTimeImmutable::createFromFormat('!' . DateTimeField::STORED, $value, new \DateTimeZone('UTC'));

        return $moment === false ? $value : $moment->setTimezone($timezone)->format('Y-m-d\TH:i');
    }
}
