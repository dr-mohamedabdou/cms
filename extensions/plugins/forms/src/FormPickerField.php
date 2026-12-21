<?php

declare(strict_types=1);

namespace CmsForms;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\FieldTypeInterface;
use Cms\Contracts\Validation\ValidationException;

/**
 * The forms/form field type: the UUID of a form, chosen from a list.
 */
final class FormPickerField implements FieldTypeInterface
{
    public function name(): string
    {
        return 'forms/form';
    }

    public function label(): string
    {
        return 'forms.field';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        $value = is_string($input) ? trim($input) : '';
        if ($value === '') {
            return null;
        }
        if (preg_match(FormRepository::UUID_PATTERN, $value) !== 1) {
            throw ValidationException::single('', 'validation.invalid');
        }

        return $value;
    }

    public function isEmpty(mixed $value): bool
    {
        return !is_string($value) || $value === '';
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return [];
    }

    public function validateConfig(array $config): array
    {
        return [];
    }

    public function template(): string
    {
        return '@forms/fields/form.html.twig';
    }
}
