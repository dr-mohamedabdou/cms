<?php

declare(strict_types=1);

namespace Cms\I18n;

/**
 * Builds the formatter for a UI or content language. Formatting options come
 * from the language's row when it exists; otherwise from built-in defaults
 * (Arabic-Indic digits for Arabic, Latin digits elsewhere).
 */
final readonly class LocaleFormatterFactory
{
    public function __construct(private LanguageRepository $languages) {}

    public function for(string $code, string $timezone): LocaleFormatter
    {
        $language = null;
        try {
            $language = $this->languages->find($code);
        } catch (\Throwable) {
            // Before installation there is no languages table.
        }

        return $language !== null
            ? LocaleFormatter::forLanguage($language, $timezone)
            : new LocaleFormatter(self::fallback($code), $timezone);
    }

    /**
     * The ICU locale (with digits and calendar keywords) used for messages.
     */
    public function icuLocale(string $code): string
    {
        return $this->for($code, 'UTC')->icuLocale;
    }

    private static function fallback(string $code): string
    {
        return Language::icu($code, $code === 'ar' ? Language::DIGITS_ARABIC : Language::DIGITS_LATIN, Language::CALENDAR_GREGORIAN);
    }
}
