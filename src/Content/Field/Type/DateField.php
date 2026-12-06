<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * A calendar date, stored as `YYYY-MM-DD` with no timezone.
 */
final class DateField extends AbstractFieldType
{
    public function name(): string
    {
        return 'date';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $text = self::string($input);
        if ($text === '') {
            return null;
        }
        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $text, new \DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw ValidationException::single('', 'validation.content.date');
        }

        return $text;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_string($value) && $value !== '' ? [IndexValue::datetime(new \DateTimeImmutable($value . ' 00:00:00', new \DateTimeZone('UTC')))] : [];
    }
}
