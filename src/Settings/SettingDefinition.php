<?php

declare(strict_types=1);

namespace Cms\Settings;

use Cms\Contracts\Validation\ValidationException;

/**
 * Typed schema of one setting. Values are validated and normalized on write and
 * read, so callers always receive the declared type.
 */
final readonly class SettingDefinition
{
    public function __construct(
        public string $namespace,
        public string $key,
        public SettingType $type,
        public mixed $default = null,
        public int $maxLength = 191,
        public bool $autoload = true,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_-]+){1,3}$/D', $namespace) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid settings namespace "%s".', $namespace));
        }
        if (preg_match('/^[a-z][a-z0-9_]{0,127}$/D', $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid setting key "%s".', $key));
        }
    }

    public function id(): string
    {
        return $this->namespace . '.' . $this->key;
    }

    /**
     * @throws ValidationException
     */
    public function normalize(mixed $value): mixed
    {
        $field = $this->key;
        $invalid = static fn(string $error = 'validation.invalid'): ValidationException => ValidationException::single($field, $error);

        return match ($this->type) {
            SettingType::Boolean => is_bool($value) ? $value : throw $invalid(),
            SettingType::Integer => is_int($value) ? $value : throw $invalid(),
            SettingType::String => $this->string($value, $invalid),
            SettingType::Text => $this->text($value, $invalid),
            SettingType::Url => self::url($this->string($value, $invalid), $invalid),
            SettingType::Email => self::email($this->string($value, $invalid), $invalid),
            SettingType::LanguageCode => self::language($value, $invalid),
            SettingType::LanguageList => self::languageList($value, $invalid),
            SettingType::Timezone => is_string($value) && in_array($value, \DateTimeZone::listIdentifiers(), true) ? $value : throw $invalid('validation.timezone'),
            SettingType::Json => is_array($value) ? $value : throw $invalid(),
            SettingType::Uuid => is_string($value) && ($value === '' || preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $value) === 1) ? strtolower($value) : throw $invalid(),
            SettingType::Slug => is_string($value) && preg_match('/^[a-z0-9]+(-[a-z0-9]+)*$/D', $value) === 1 && strlen($value) <= 96 ? $value : throw $invalid('validation.slug'),
        };
    }

    /**
     * @param \Closure(string=): ValidationException $invalid
     */
    private function string(mixed $value, \Closure $invalid): string
    {
        if (!is_string($value)) {
            throw $invalid();
        }
        $value = trim($value);
        if ($value === '') {
            throw $invalid('validation.required');
        }
        if (mb_strlen($value) > $this->maxLength || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1) {
            throw $invalid('validation.too_long');
        }

        return $value;
    }

    /**
     * @param \Closure(string=): ValidationException $invalid
     */
    private function text(mixed $value, \Closure $invalid): string
    {
        if (!is_string($value)) {
            throw $invalid();
        }
        $value = trim(str_replace(["\r\n", "\r"], "\n", $value));
        if (mb_strlen($value) > $this->maxLength || preg_match('//u', $value) !== 1 || preg_match('/[\x00-\x09\x0B-\x1F\x7F]/', $value) === 1) {
            throw $invalid('validation.too_long');
        }

        return $value;
    }

    /**
     * Canonical site URL: http(s), host, optional port and path, no query or fragment.
     *
     * @param \Closure(string=): ValidationException $invalid
     */
    public static function url(string $value, \Closure $invalid): string
    {
        $parts = parse_url($value);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || !in_array(strtolower($parts['scheme']), ['http', 'https'], true)
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])) {
            throw $invalid('validation.url');
        }

        return rtrim($value, '/');
    }

    /**
     * @param \Closure(string=): ValidationException $invalid
     */
    private static function email(string $value, \Closure $invalid): string
    {
        return filter_var($value, FILTER_VALIDATE_EMAIL) !== false ? $value : throw $invalid('validation.email');
    }

    /**
     * @param \Closure(string=): ValidationException $invalid
     */
    private static function language(mixed $value, \Closure $invalid): string
    {
        return is_string($value) && preg_match('/^[a-z]{2,3}(-[A-Z]{2})?$/D', $value) === 1 ? $value : throw $invalid('validation.language');
    }

    /**
     * @param \Closure(string=): ValidationException $invalid
     *
     * @return non-empty-list<string>
     */
    private static function languageList(mixed $value, \Closure $invalid): array
    {
        if (!is_array($value) || $value === [] || !array_is_list($value)) {
            throw $invalid('validation.language');
        }
        $languages = [];
        foreach ($value as $code) {
            $languages[] = self::language($code, $invalid);
        }

        return array_values(array_unique($languages));
    }
}
