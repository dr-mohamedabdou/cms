<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Content\Field\FieldDefinitions;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * A set of nested fields stored together: `{"sub_key": value, ...}`.
 * Config: fields, a list of field definitions (checked by the field group service).
 */
final class GroupField extends AbstractFieldType
{
    public const int MAX_DEPTH = 3;

    public function name(): string
    {
        return 'group';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        return self::normalizeRow($input, FieldDefinitions::nested($field->config), $context);
    }

    public function isEmpty(mixed $value): bool
    {
        return !is_array($value) || array_filter($value, static fn(mixed $v): bool => $v !== null && $v !== '' && $v !== [] && $v !== false) === [];
    }

    public function validateConfig(array $config): array
    {
        $fields = $config['fields'] ?? null;

        return is_array($fields) && $fields !== [] && array_is_list($fields) && count($fields) <= 50 ? [] : ['fields' => 'validation.content.nested_fields'];
    }

    /**
     * @param list<FieldDefinition> $fields
     *
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public static function normalizeRow(mixed $input, array $fields, FieldContext $context): array
    {
        if ($context->depth >= self::MAX_DEPTH) {
            throw ValidationException::single('', 'validation.content.too_deep');
        }
        if ($input !== null && $input !== '' && !is_array($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        $input = is_array($input) ? $input : [];
        $row = [];
        $errors = [];
        foreach ($fields as $sub) {
            try {
                $row[$sub->key] = $context->normalizeNested($sub, $input[$sub->key] ?? null);
            } catch (ValidationException $e) {
                foreach ($e->errors as $path => $error) {
                    $errors[$path === '' ? $sub->key : $sub->key . '.' . $path] = $error;
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return $row;
    }
}
