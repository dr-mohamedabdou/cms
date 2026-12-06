<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * A moment in time. The form sends local time (`YYYY-MM-DDTHH:MM`) in the
 * site's timezone; the value is stored in UTC as `YYYY-MM-DDTHH:MM:SSZ`.
 */
final class DateTimeField extends AbstractFieldType
{
    public const string STORED = 'Y-m-d\TH:i:s\Z';

    public function name(): string
    {
        return 'datetime';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $text = self::string($input);
        if ($text === '') {
            return null;
        }
        $utc = new \DateTimeZone('UTC');
        $stored = \DateTimeImmutable::createFromFormat('!' . self::STORED, $text, $utc);
        if ($stored !== false && $stored->format(self::STORED) === $text) {
            return $text;
        }
        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
            $local = \DateTimeImmutable::createFromFormat($format, $text, $context->timezone);
            if ($local !== false && $local->format(substr($format, 1)) === $text) {
                return $local->setTimezone($utc)->format(self::STORED);
            }
        }

        throw ValidationException::single('', 'validation.content.datetime');
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        if (!is_string($value) || $value === '') {
            return [];
        }
        $date = \DateTimeImmutable::createFromFormat('!' . self::STORED, $value, new \DateTimeZone('UTC'));

        return $date === false ? [] : [IndexValue::datetime($date)];
    }
}
