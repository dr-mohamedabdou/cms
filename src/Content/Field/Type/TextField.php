<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * A single line of plain text. Config: max_length (1 to 1000, default 255).
 */
final class TextField extends AbstractFieldType
{
    public function name(): string
    {
        return 'text';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = self::string($input);
        self::assertPrintable($value, false);
        if (mb_strlen($value) > self::intConfig($field->config, 'max_length', 255)) {
            throw ValidationException::single('', 'validation.too_long');
        }

        return $value;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_string($value) && $value !== '' ? [IndexValue::string($value)] : [];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        self::checkInt($config, 'max_length', 1, 1000, $errors);

        return $errors;
    }
}
