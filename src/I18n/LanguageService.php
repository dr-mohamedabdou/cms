<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Psr\Clock\ClockInterface;

/**
 * Manages the site's languages (ADR-024). Exactly one language is the default
 * and it is always enabled. Languages are never deleted, so content written
 * in one (Phase 6) is never orphaned; disable them instead.
 */
final readonly class LanguageService
{
    public const string PERMISSION = 'languages.manage';

    private const string CODE = '/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D';
    private const string LOCALE = '/^[a-z]{2,3}(_[A-Za-z0-9]{2,8})*$/D';
    private const string PREFIX = '/^[a-z0-9][a-z0-9-]{0,15}$/D';
    // ICU date pattern letters, quotes, spaces and common separators only.
    private const string DATE_FORMAT = "/^[GyYuUrQqMLlwWdDFgEecabBhHkKjJmsSAzZOvVXx ,.\\/:'\\-\u{060C}]{1,64}$/Du";

    public function __construct(
        private LanguageRepository $languages,
        private AuthorizerInterface $authorizer,
        private AuditLoggerInterface $audit,
        private ClockInterface $clock,
    ) {}

    /**
     * @param array<string, mixed> $input code, locale, name, native_name, direction, url_prefix, digits, calendar, date_format, sort
     *
     * @throws ValidationException
     */
    public function create(array $input): Language
    {
        $this->authorizer->authorize(self::PERMISSION);
        $code = is_string($input['code'] ?? null) ? strtolower(trim($input['code'])) : '';
        $errors = [];
        if (preg_match(self::CODE, $code) !== 1) {
            $errors['code'] = 'validation.language.code';
        } elseif ($this->languages->find($code) !== null) {
            $errors['code'] = 'validation.language.code_taken';
        }
        [$values, $fieldErrors] = $this->normalize($input, null);
        $errors += $fieldErrors;
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = $this->clock->now();
        $this->languages->insert(['code' => $code, 'is_default' => false, 'is_enabled' => false, 'created_at' => $now, 'updated_at' => $now] + $values);
        $this->audit->record('language.created', 'language', $code, $values);

        return $this->languages->find($code) ?? throw new \LogicException('The language was not stored.');
    }

    /**
     * @param array<string, mixed> $input as for create(), without code
     *
     * @throws ValidationException
     */
    public function update(string $code, array $input): Language
    {
        $this->authorizer->authorize(self::PERMISSION);
        $language = $this->require($code);
        [$values, $errors] = $this->normalize($input, $code);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->languages->update($code, $values + ['updated_at' => $this->clock->now()]);
        $changes = array_filter($values, static fn(mixed $v, string $k): bool => $v !== self::current($language, $k), ARRAY_FILTER_USE_BOTH);
        if ($changes !== []) {
            $this->audit->record('language.updated', 'language', $code, ['changes' => $changes]);
        }

        return $this->require($code);
    }

    public function enable(string $code): void
    {
        $this->authorizer->authorize(self::PERMISSION);
        if ($this->require($code)->isEnabled) {
            return;
        }
        $this->languages->update($code, ['is_enabled' => true, 'updated_at' => $this->clock->now()]);
        $this->audit->record('language.enabled', 'language', $code);
    }

    /**
     * @throws ValidationException when the language is the default
     */
    public function disable(string $code): void
    {
        $this->authorizer->authorize(self::PERMISSION);
        $language = $this->require($code);
        if ($language->isDefault) {
            throw ValidationException::single('code', 'validation.language.disable_default');
        }
        if (!$language->isEnabled) {
            return;
        }
        $this->languages->update($code, ['is_enabled' => false, 'updated_at' => $this->clock->now()]);
        $this->audit->record('language.disabled', 'language', $code);
    }

    /**
     * Makes the language the default, enabling it if needed.
     */
    public function makeDefault(string $code): void
    {
        $this->authorizer->authorize(self::PERMISSION);
        $language = $this->require($code);
        if ($language->isDefault) {
            return;
        }
        $previous = $this->languages->default()?->code;
        $this->languages->makeDefault($code, $this->clock->now());
        $this->audit->record('language.default_changed', 'language', $code, ['from' => $previous]);
    }

    /**
     * Sets the enabled languages and the default in one step (installer).
     *
     * @param non-empty-list<string> $enabled
     *
     * @throws ValidationException
     */
    public function configure(array $enabled, string $default): void
    {
        $this->authorizer->authorize(self::PERMISSION);
        foreach ([...$enabled, $default] as $code) {
            if ($this->languages->find($code) === null) {
                throw ValidationException::single('languages', 'validation.language');
            }
        }
        if (!in_array($default, $enabled, true)) {
            throw ValidationException::single('default_language', 'validation.default_language');
        }
        $now = $this->clock->now();
        $this->languages->makeDefault($default, $now);
        foreach ($this->languages->all() as $language) {
            $this->languages->update($language->code, ['is_enabled' => in_array($language->code, $enabled, true), 'updated_at' => $now]);
        }
        $this->audit->record('language.configured', 'language', $default, ['enabled' => $enabled, 'default' => $default]);
    }

    /**
     * @param array<string, mixed> $input
     *
     * @return array{0: array<string, mixed>, 1: array<string, string>}
     */
    private function normalize(array $input, ?string $code): array
    {
        $errors = [];
        $text = static fn(string $field): string => is_string($input[$field] ?? null) ? trim($input[$field]) : '';

        $locale = str_replace('-', '_', $text('locale'));
        if (preg_match(self::LOCALE, $locale) !== 1 || !self::localeIsKnown($locale)) {
            $errors['locale'] = 'validation.language.locale';
        }
        foreach (['name', 'native_name'] as $field) {
            $value = $text($field);
            if ($value === '') {
                $errors[$field] = 'validation.required';
            } elseif (mb_strlen($value) > 64 || preg_match('/[\p{Cc}\p{Cf}]/u', $value) === 1) {
                $errors[$field] = 'validation.too_long';
            }
        }
        $direction = $text('direction');
        if (!in_array($direction, ['ltr', 'rtl'], true)) {
            $errors['direction'] = 'validation.invalid';
        }
        $prefix = strtolower($text('url_prefix'));
        if (preg_match(self::PREFIX, $prefix) !== 1) {
            $errors['url_prefix'] = 'validation.slug';
        } elseif ($this->languages->urlPrefixTaken($prefix, $code)) {
            $errors['url_prefix'] = 'validation.language.prefix_taken';
        }
        $digits = $text('digits');
        if (!in_array($digits, [Language::DIGITS_LATIN, Language::DIGITS_ARABIC], true)) {
            $errors['digits'] = 'validation.invalid';
        }
        $calendar = $text('calendar');
        if (!in_array($calendar, [Language::CALENDAR_GREGORIAN, Language::CALENDAR_HIJRI], true)) {
            $errors['calendar'] = 'validation.invalid';
        }
        $dateFormat = $text('date_format');
        if ($dateFormat !== '' && (preg_match(self::DATE_FORMAT, $dateFormat) !== 1 || !self::patternWorks($dateFormat))) {
            $errors['date_format'] = 'validation.language.date_format';
        }
        $sort = $input['sort'] ?? 0;
        $sort = is_int($sort) ? $sort : (is_string($sort) && preg_match('/^\d{1,4}$/D', trim($sort)) === 1 ? (int) trim($sort) : -1);
        if ($sort < 0 || $sort > 9999) {
            $errors['sort'] = 'validation.language.sort';
        }

        return [[
            'locale' => $locale,
            'name' => $text('name'),
            'native_name' => $text('native_name'),
            'direction' => $direction,
            'url_prefix' => $prefix,
            'digits' => $digits,
            'calendar' => $calendar,
            'date_format' => $dateFormat === '' ? null : $dateFormat,
            'sort' => $sort,
        ], $errors];
    }

    private function require(string $code): Language
    {
        return $this->languages->find($code) ?? throw ValidationException::single('code', 'validation.language.unknown');
    }

    private static function current(Language $language, string $field): mixed
    {
        return match ($field) {
            'locale' => $language->locale,
            'name' => $language->name,
            'native_name' => $language->nativeName,
            'direction' => $language->direction,
            'url_prefix' => $language->urlPrefix,
            'digits' => $language->digits,
            'calendar' => $language->calendar,
            'date_format' => $language->dateFormat,
            'sort' => $language->sort,
            default => null,
        };
    }

    private static function localeIsKnown(string $locale): bool
    {
        $primary = \Locale::getPrimaryLanguage($locale);

        return is_string($primary) && $primary !== '' && \Locale::getDisplayLanguage($locale, 'en') !== $primary;
    }

    private static function patternWorks(string $pattern): bool
    {
        try {
            return (new \IntlDateFormatter('en', \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, 'UTC', null, $pattern))->format(0) !== false;
        } catch (\Throwable) {
            return false;
        }
    }
}
