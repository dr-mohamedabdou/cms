<?php

declare(strict_types=1);

namespace Cms\Content\Field\Type;

use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Content\FieldTypeInterface;
use Cms\Contracts\Validation\ValidationException;

/**
 * Shared behaviour of the core field types.
 *
 * @internal
 */
abstract class AbstractFieldType implements FieldTypeInterface
{
    public function label(): string
    {
        return 'fields.type.' . $this->name();
    }

    public function isEmpty(mixed $value): bool
    {
        return $value === null || $value === '' || $value === [];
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
        return 'admin/content/fields/' . $this->name() . '.html.twig';
    }

    /**
     * Trimmed single string input, or '' for null. Rejects arrays and objects.
     */
    protected static function string(mixed $input): string
    {
        if ($input === null) {
            return '';
        }
        if (is_int($input) || is_float($input)) {
            return (string) $input;
        }
        if (!is_string($input)) {
            throw ValidationException::single('', 'validation.invalid');
        }
        if (!mb_check_encoding($input, 'UTF-8')) {
            throw ValidationException::single('', 'validation.invalid');
        }

        return trim(str_replace(["\r\n", "\r"], "\n", $input));
    }

    /**
     * Rejects control and format characters other than line feeds (and tabs, when allowed).
     */
    protected static function assertPrintable(string $value, bool $multiline): void
    {
        $pattern = $multiline ? '/[^\P{Cc}\n\t]|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u' : '/\p{Cc}|[\x{202A}-\x{202E}\x{2066}-\x{2069}]/u';
        if (preg_match($pattern, $value) === 1) {
            throw ValidationException::single('', 'validation.invalid');
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    protected static function intConfig(array $config, string $key, int $default): int
    {
        $value = $config[$key] ?? $default;

        return is_int($value) ? $value : $default;
    }

    /**
     * Checks that config[$key], when set, is an integer in range.
     *
     * @param array<string, mixed> $config
     * @param array<string, string> $errors
     */
    protected static function checkInt(array $config, string $key, int $min, int $max, array &$errors): void
    {
        if (array_key_exists($key, $config) && (!is_int($config[$key]) || $config[$key] < $min || $config[$key] > $max)) {
            $errors[$key] = 'validation.invalid';
        }
    }
}
