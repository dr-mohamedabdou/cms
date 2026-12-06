<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldContext;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\IndexValue;
use Cms\Contracts\Validation\ValidationException;

/**
 * A number. Config: integer (bool), min, max. Input accepts Western and
 * Arabic-Indic digits, a leading minus sign and one decimal separator.
 */
final class NumberField extends AbstractFieldType
{
    private const float LIMIT = 1e14;

    public function name(): string
    {
        return 'number';
    }

    public function normalize(mixed $input, FieldDefinition $field, FieldContext $context): mixed
    {
        if (is_int($input) || is_float($input)) {
            $number = $input;
        } else {
            $text = self::string($input);
            if ($text === '') {
                return null;
            }
            $text = strtr($text, ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9', '٫' => '.', '−' => '-']);
            if (preg_match('/^-?\d{1,15}(\.\d{1,6})?$/D', $text) !== 1) {
                throw ValidationException::single('', 'validation.content.number');
            }
            $number = str_contains($text, '.') ? (float) $text : (int) $text;
        }
        if (is_float($number) && (!is_finite($number) || abs($number) >= self::LIMIT)) {
            throw ValidationException::single('', 'validation.content.number');
        }
        if (($field->config['integer'] ?? false) === true) {
            if (is_float($number) && floor($number) !== $number) {
                throw ValidationException::single('', 'validation.content.integer');
            }
            $number = (int) $number;
        }
        $min = $field->config['min'] ?? null;
        $max = $field->config['max'] ?? null;
        if ((is_int($min) || is_float($min)) && $number < $min) {
            throw ValidationException::single('', 'validation.content.number_range');
        }
        if ((is_int($max) || is_float($max)) && $number > $max) {
            throw ValidationException::single('', 'validation.content.number_range');
        }

        return $number;
    }

    public function indexValues(mixed $value, FieldDefinition $field): array
    {
        return is_int($value) || is_float($value) ? [IndexValue::number($value)] : [];
    }

    public function validateConfig(array $config): array
    {
        $errors = [];
        if (array_key_exists('integer', $config) && !is_bool($config['integer'])) {
            $errors['integer'] = 'validation.invalid';
        }
        foreach (['min', 'max'] as $key) {
            if (array_key_exists($key, $config) && $config[$key] !== null && !is_int($config[$key]) && !is_float($config[$key])) {
                $errors[$key] = 'validation.invalid';
            }
        }
        $min = $config['min'] ?? null;
        $max = $config['max'] ?? null;
        if ((is_int($min) || is_float($min)) && (is_int($max) || is_float($max)) && $min > $max) {
            $errors['max'] = 'validation.content.number_range';
        }

        return $errors;
    }
}
