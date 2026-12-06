<?php

declare(strict_types=1);

namespace Cms\I18n;

/**
 * Formats dates and numbers for one language and timezone (ADR-024): Latin or
 * Arabic-Indic digits, Gregorian or Hijri (Umm al-Qura) calendar, and an
 * optional per-language date pattern. Passed to templates as "fmt".
 */
final readonly class LocaleFormatter
{
    private const array STYLES = [
        'none' => \IntlDateFormatter::NONE,
        'short' => \IntlDateFormatter::SHORT,
        'medium' => \IntlDateFormatter::MEDIUM,
        'long' => \IntlDateFormatter::LONG,
        'full' => \IntlDateFormatter::FULL,
    ];

    /**
     * @param string $icuLocale e.g. "ar@numbers=arab;calendar=islamic-umalqura"
     */
    public function __construct(
        public string $icuLocale,
        public string $timezone,
        private ?string $datePattern = null,
    ) {}

    public static function forLanguage(Language $language, string $timezone): self
    {
        return new self($language->icuLocale(), $timezone, $language->dateFormat);
    }

    /**
     * A date without the time ("medium" by default, or the language's pattern).
     */
    public function date(?\DateTimeInterface $value, string $style = 'medium'): string
    {
        if ($value === null) {
            return '';
        }

        return $this->format($value, $this->datePattern ?? $this->pattern($style, 'none'));
    }

    /**
     * A date and time, in the configured timezone.
     */
    public function dateTime(?\DateTimeInterface $value, string $dateStyle = 'medium', string $timeStyle = 'short'): string
    {
        if ($value === null) {
            return '';
        }
        $pattern = $this->datePattern === null
            ? $this->pattern($dateStyle, $timeStyle)
            : $this->datePattern . ' ' . $this->pattern('none', $timeStyle);

        return $this->format($value, $pattern);
    }

    /**
     * Machine-readable value for <time datetime="…">.
     */
    public function iso(?\DateTimeInterface $value): string
    {
        return $value === null ? '' : \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    public function number(int|float $value, int $decimals = 0): string
    {
        $formatter = new \NumberFormatter($this->icuLocale, \NumberFormatter::DECIMAL);
        $formatter->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
        $formatted = $formatter->format($value);

        return $formatted === false ? (string) $value : $formatted;
    }

    private function format(\DateTimeInterface $value, string $pattern): string
    {
        $formatter = new \IntlDateFormatter($this->icuLocale, \IntlDateFormatter::NONE, \IntlDateFormatter::NONE, $this->timezone, $this->calendar(), $pattern);
        $formatted = $formatter->format($value);

        return $formatted === false ? $value->format('Y-m-d H:i') : $formatted;
    }

    private function pattern(string $dateStyle, string $timeStyle): string
    {
        $pattern = (new \IntlDateFormatter(
            $this->icuLocale,
            self::STYLES[$dateStyle] ?? \IntlDateFormatter::MEDIUM,
            self::STYLES[$timeStyle] ?? \IntlDateFormatter::SHORT,
            $this->timezone,
            $this->calendar(),
        ))->getPattern();

        return is_string($pattern) && $pattern !== '' ? $pattern : 'yyyy-MM-dd HH:mm';
    }

    private function calendar(): int
    {
        return str_contains($this->icuLocale, 'calendar=') ? \IntlDateFormatter::TRADITIONAL : \IntlDateFormatter::GREGORIAN;
    }
}
