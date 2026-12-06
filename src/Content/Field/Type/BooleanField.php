<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * A yes/no checkbox. An unchecked box sends nothing, which is false.
 */
final class BooleanField extends AbstractFieldType
{
    public function name(): string
    {
        return 'boolean';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        return match ($input) {
            true, 1, '1', 'on', 'true' => true,
            false, 0, null, '', '0', 'false' => false,
            default => throw ValidationException::single('', 'validation.invalid'),
        };
    }

    public function isEmpty(mixed $value): bool
    {
        return $value !== true;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return [IndexValue::number($value === true ? 1 : 0)];
    }
}
