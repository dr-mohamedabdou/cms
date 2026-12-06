<?php

declare(strict_types=1);

namespace Cms\Content\Field;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * Validates and normalizes submitted values against field definitions.
 *
 * @internal
 */
final readonly class FieldNormalizer
{
    public function __construct(private FieldTypeRegistry $types) {}

    /**
     * @param list<FieldDefinition> $fields
     * @param array<mixed> $input key => submitted value
     *
     * @return array<string, mixed> key => stored value
     *
     * @throws ValidationException errors keyed `{key}` or `{key}.{sub-path}`
     */
    public function normalizeAll(array $fields, array $input, string $language, \DateTimeZone $timezone): array
    {
        $context = $this->context($language, $timezone);
        $values = [];
        $errors = [];
        foreach ($fields as $field) {
            try {
                $values[$field->key] = $this->normalizeOne($field, $input[$field->key] ?? null, $context);
            } catch (ValidationException $e) {
                foreach ($e->errors as $path => $error) {
                    $errors[$path === '' ? $field->key : $field->key . '.' . $path] = $error;
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $values;
    }

    /**
     * @throws ValidationException errors keyed by sub-path ('' for the field)
     */
    public function normalizeOne(FieldDefinition $field, mixed $input, FieldContext $context): mixed
    {
        if (!$this->types->has($field->type)) {
            throw ValidationException::single('', 'validation.content.unknown_type');
        }
        $type = $this->types->get($field->type);
        $value = $type->normalize($input, $field, $context);
        if ($field->required && $type->isEmpty($value)) {
            throw ValidationException::single('', 'validation.required');
        }

        return $value;
    }

    public function context(string $language, \DateTimeZone $timezone): FieldContext
    {
        return new FieldContext($language, $timezone, $this->normalizeOne(...));
    }

    /**
     * Index rows for the indexed fields among $fields.
     *
     * @param list<FieldDefinition> $fields
     * @param array<string, mixed> $values
     *
     * @return array<string, list<IndexValue>> key => values
     */
    public function indexValues(array $fields, array $values): array
    {
        $index = [];
        foreach ($fields as $field) {
            if ($field->indexed && $this->types->has($field->type) && array_key_exists($field->key, $values)) {
                $index[$field->key] = array_slice($this->types->get($field->type)->indexValues($values[$field->key], $field), 0, 100);
            }
        }

        return $index;
    }
}
