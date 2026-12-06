<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * A colour as `#rrggbb`, lower case.
 */
final class ColorField extends AbstractFieldType
{
    public function name(): string
    {
        return 'color';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = strtolower(self::string($input));
        if ($value === '') {
            return null;
        }
        if (preg_match('/^#[0-9a-f]{6}$/D', $value) !== 1) {
            throw ValidationException::single('', 'validation.content.color');
        }

        return $value;
    }
}
