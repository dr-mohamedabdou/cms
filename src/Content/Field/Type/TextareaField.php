<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * Plain text over several lines. Config: max_length (1 to 65000, default 10000), rows (2 to 30).
 */
final class TextareaField extends AbstractFieldType
{
    public function name(): string
    {
        return 'textarea';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = self::string($input);
        self::assertPrintable($value, true);
        if (mb_strlen($value) > self::intConfig($field->config, 'max_length', 10000)) {
            throw ValidationException::single('', 'validation.too_long');
        }

        return $value;
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        self::checkInt($config, 'max_length', 1, 65000, $errors);
        self::checkInt($config, 'rows', 2, 30, $errors);

        return $errors;
    }
}
