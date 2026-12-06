<?php

declare(strict_types=1);

namespace Cms\Content\Field;

use Cms\Contracts\Content\FieldDefinition;

/**
 * Builds field definitions from their stored array form (nested fields of
 * groups and repeaters, block attributes in JSON).
 *
 * @internal
 */
final class FieldDefinitions
{
    private function __construct() {}

    /**
     * @param array<mixed> $data key, type, label, help, config, required, translatable, indexed
     *
     * @throws \InvalidArgumentException when the shape is wrong
     */
    public static function fromArray(array $data): FieldDefinition
    {
        $key = $data['key'] ?? null;
        $type = $data['type'] ?? null;
        if (!is_string($key) || !is_string($type)) {
            throw new \InvalidArgumentException('A field needs a key and a type.');
        }

        return new FieldDefinition(
            $key,
            $type,
            self::texts($data['label'] ?? []),
            self::texts($data['help'] ?? []),
            self::config($data['config'] ?? []),
            ($data['required'] ?? false) === true,
            ($data['translatable'] ?? true) !== false,
            ($data['indexed'] ?? false) === true,
        );
    }

    /**
     * @return array<string, mixed>
     */
    public static function toArray(FieldDefinition $field): array
    {
        return [
            'key' => $field->key,
            'type' => $field->type,
            'label' => $field->label,
            'help' => $field->help,
            'config' => $field->config,
            'required' => $field->required,
            'translatable' => $field->translatable,
            'indexed' => $field->indexed,
        ];
    }

    /**
     * Nested fields of a group or repeater config.
     *
     * @param array<string, mixed> $config
     *
     * @return list<FieldDefinition>
     */
    public static function nested(array $config): array
    {
        $fields = [];
        foreach (is_array($config['fields'] ?? null) ? $config['fields'] : [] as $data) {
            if (is_array($data)) {
                $fields[] = self::fromArray($data);
            }
        }

        return $fields;
    }

    /**
     * @return array<string, string>
     */
    public static function texts(mixed $value): array
    {
        $texts = [];
        foreach (is_array($value) ? $value : [] as $locale => $text) {
            if (is_string($locale) && is_string($text)) {
                $texts[$locale] = $text;
            }
        }

        return $texts;
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(mixed $value): array
    {
        $config = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (is_string($key)) {
                $config[$key] = $item;
            }
        }

        return $config;
    }
}
