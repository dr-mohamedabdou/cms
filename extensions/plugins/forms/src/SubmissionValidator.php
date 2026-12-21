<?php

declare(strict_types=1);

namespace CmsForms;

/**
 * Checks what a visitor sent against a form's fields (ADR-033). Input is
 * the raw value of each field ("f_{key}"): a string, or a list of strings
 * for checkboxes. The result keeps the cleaned values and an error per
 * field, as plugin translation keys.
 */
final class SubmissionValidator
{
    private const array DIGITS = ['٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4', '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9'];

    private function __construct() {}

    /**
     * @param list<array<string, mixed>> $fields
     * @param array<string, string|list<string>> $input
     *
     * @return array{values: array<string, string|list<string>>, errors: array<string, string>}
     */
    public static function validate(array $fields, array $input): array
    {
        $values = $errors = [];
        foreach ($fields as $field) {
            $type = is_string($field['type'] ?? null) ? $field['type'] : '';
            $key = is_string($field['key'] ?? null) ? $field['key'] : '';
            if ($type === 'paragraph' || $key === '') {
                continue;
            }
            $raw = $input[$key] ?? ($type === 'checkboxes' ? [] : '');
            [$value, $error] = self::check($field, $type, $raw);
            $values[$key] = $value;
            if ($error !== null) {
                $errors[$key] = $error;
            }
        }

        return ['values' => $values, 'errors' => $errors];
    }

    /**
     * @param array<string, mixed> $field
     * @param string|list<string> $raw
     *
     * @return array{0: string|list<string>, 1: ?string}
     */
    private static function check(array $field, string $type, string|array $raw): array
    {
        $required = ($field['required'] ?? false) === true;
        $options = is_array($field['options'] ?? null) ? array_values(array_filter($field['options'], 'is_string')) : [];

        if ($type === 'checkboxes') {
            $chosen = is_array($raw) ? array_values(array_unique(array_filter($raw, static fn(string $v): bool => in_array($v, $options, true)))) : [];
            if (is_array($raw) && count($chosen) !== count(array_unique($raw))) {
                return [$chosen, 'forms.invalid.choice'];
            }

            return [$chosen, $required && $chosen === [] ? 'forms.invalid.required_choice' : null];
        }
        $value = is_string($raw) ? self::clean($raw, $type === 'textarea') : '';
        if ($value === '') {
            if (!$required) {
                return ['', null];
            }

            return ['', match ($type) {
                'select', 'radio' => 'forms.invalid.required_choice',
                'consent' => 'forms.invalid.required_consent',
                default => 'forms.invalid.required',
            }];
        }

        $min = is_int($field['min'] ?? null) ? $field['min'] : null;
        $max = is_int($field['max'] ?? null) ? $field['max'] : null;
        $error = match ($type) {
            'text' => mb_strlen($value) > ($max ?? FormSchema::TEXT_MAX) ? 'forms.invalid.too_long' : ($min !== null && mb_strlen($value) < $min ? 'forms.invalid.too_short' : null),
            'textarea' => mb_strlen($value) > ($max ?? FormSchema::TEXTAREA_MAX) ? 'forms.invalid.too_long' : ($min !== null && mb_strlen($value) < $min ? 'forms.invalid.too_short' : null),
            'email' => mb_strlen($value) > 254 || filter_var($value, FILTER_VALIDATE_EMAIL) === false ? 'forms.invalid.email' : null,
            'tel' => preg_match('/^\+?[0-9 ()\-.]{3,32}$/D', $value = strtr($value, self::DIGITS)) === 1 ? null : 'forms.invalid.tel',
            'url' => self::isWebAddress($value) ? null : 'forms.invalid.url',
            'number' => self::numberError($value = strtr($value, self::DIGITS), $min, $max),
            'date' => self::isDate($value = strtr($value, self::DIGITS)) ? null : 'forms.invalid.date',
            'select', 'radio' => in_array($value, $options, true) ? null : 'forms.invalid.choice',
            'consent' => $value === '1' ? null : 'forms.invalid.choice',
            default => 'forms.invalid.choice',
        };

        return [$value, $error];
    }

    /** Trims, keeps valid UTF-8 and removes control characters (keeping line breaks in multi-line text). */
    private static function clean(string $value, bool $multiline): string
    {
        if (!mb_check_encoding($value, 'UTF-8') || strlen($value) > 65_536) {
            return '';
        }
        $value = str_replace("\r\n", "\n", $value);
        $value = (string) preg_replace($multiline ? '/[\x00-\x08\x0B-\x1F\x7F]/u' : '/[\x00-\x1F\x7F]/u', $multiline ? '' : ' ', $value);

        return trim($value);
    }

    private static function isWebAddress(string $value): bool
    {
        if (mb_strlen($value) > 2000 || filter_var($value, FILTER_VALIDATE_URL) === false) {
            return false;
        }
        $scheme = strtolower((string) parse_url($value, PHP_URL_SCHEME));

        return $scheme === 'https' || $scheme === 'http';
    }

    private static function numberError(string $value, ?int $min, ?int $max): ?string
    {
        if (preg_match('/^-?\d{1,12}([.,]\d{1,4})?$/D', $value) !== 1) {
            return 'forms.invalid.number';
        }
        $number = (float) str_replace(',', '.', $value);
        if (($min !== null && $number < $min) || ($max !== null && $number > $max)) {
            return 'forms.invalid.range';
        }

        return null;
    }

    private static function isDate(string $value): bool
    {
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $m) !== 1) {
            return false;
        }

        return checkdate((int) $m[2], (int) $m[3], (int) $m[1]);
    }
}
