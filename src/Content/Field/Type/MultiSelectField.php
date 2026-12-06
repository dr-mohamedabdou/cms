<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * Any number of values from a fixed list, kept in the list's order. Config:
 * options (as for select).
 */
final class MultiSelectField extends AbstractFieldType
{
    public function name(): string
    {
        return 'multi_select';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if ($input === null || $input === '') {
            return [];
        }
        if (!is_array($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        $allowed = SelectField::values($field->config);
        $chosen = [];
        foreach ($input as $value) {
            if (!is_string($value) || !in_array($value, $allowed, true)) {
                throw ValidationException::single('', 'validation.invalid');
            }
            $chosen[$value] = true;
        }

        return array_values(array_filter($allowed, static fn(string $v): bool => isset($chosen[$v])));
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_array($value) ? array_values(array_map(static fn(mixed $v): IndexValue => IndexValue::string(is_string($v) ? $v : ''), $value)) : [];
    }

    public function validateConfig(array $config): array
    {
        return SelectField::optionErrors($config);
    }
}
