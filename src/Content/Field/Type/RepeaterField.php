<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Content\Field\FieldDefinitions;
use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Validation\ValidationException;

/**
 * A list of rows, each a set of nested fields. Config: fields, min (0 to
 * 100), max (1 to 100, default 50).
 */
final class RepeaterField extends AbstractFieldType
{
    public function name(): string
    {
        return 'repeater';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if ($input === null || $input === '') {
            $input = [];
        }
        if (!is_array($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        $fields = FieldDefinitions::nested($field->config);
        $rows = [];
        $errors = [];
        foreach (array_values($input) as $index => $rowInput) {
            try {
                $rows[] = GroupField::normalizeRow($rowInput, $fields, $context);
            } catch (ValidationException $e) {
                foreach ($e->errors as $path => $error) {
                    $errors[$path === '' ? (string) $index : $index . '.' . $path] = $error;
                }
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $count = count($rows);
        if ($count > self::intConfig($field->config, 'max', 50)) {
            throw ValidationException::single('', 'validation.content.too_many');
        }
        if ($count > 0 && $count < self::intConfig($field->config, 'min', 0)) {
            throw ValidationException::single('', 'validation.content.too_few');
        }

        return $rows;
    }

    public function validateConfig(array $config): array
    {
        $fields = $config['fields'] ?? null;
        $errors = is_array($fields) && $fields !== [] && array_is_list($fields) && count($fields) <= 50 ? [] : ['fields' => 'validation.content.nested_fields'];
        self::checkInt($config, 'min', 0, 100, $errors);
        self::checkInt($config, 'max', 1, 100, $errors);

        return $errors;
    }
}
