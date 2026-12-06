<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * One value from a fixed list. Config: options, a list of
 * `{"value": "...", "label": {"en": "...", "ar": "..."}}`.
 */
final class SelectField extends AbstractFieldType
{
    public function name(): string
    {
        return 'select';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = self::string($input);
        if ($value === '') {
            return null;
        }
        if (!in_array($value, self::values($field->config), true)) {
            throw ValidationException::single('', 'validation.invalid');
        }

        return $value;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_string($value) && $value !== '' ? [IndexValue::string($value)] : [];
    }

    public function validateConfig(array $config): array
    {
        return self::optionErrors($config);
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return list<string>
     */
    public static function values(array $config): array
    {
        $values = [];
        foreach (is_array($config['options'] ?? null) ? $config['options'] : [] as $option) {
            if (is_array($option) && is_string($option['value'] ?? null)) {
                $values[] = $option['value'];
            }
        }

        return $values;
    }

    /**
     * @param array<string, mixed> $config
     *
     * @return array<string, string>
     */
    public static function optionErrors(array $config): array
    {
        $options = $config['options'] ?? null;
        if (!is_array($options) || $options === [] || count($options) > 200 || !array_is_list($options)) {
            return ['options' => 'validation.content.options'];
        }
        $seen = [];
        foreach ($options as $option) {
            $value = is_array($option) ? ($option['value'] ?? null) : null;
            $label = is_array($option) ? ($option['label'] ?? null) : null;
            if (!is_string($value) || preg_match('/^[\p{L}\p{N}_.\-]{1,64}$/Du', $value) !== 1 || isset($seen[$value]) || !is_array($label)) {
                return ['options' => 'validation.content.options'];
            }
            foreach ($label as $locale => $text) {
                if (!is_string($locale) || !is_string($text) || mb_strlen($text) > 191) {
                    return ['options' => 'validation.content.options'];
                }
            }
            $seen[$value] = true;
        }

        return [];
    }
}
