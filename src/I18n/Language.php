<?php

declare(strict_types=1);

namespace Cms\I18n;

use Cms\Database\Row;

/**
 * A row of {prefix}languages: a content language and how values are
 * formatted in it (ADR-024).
 */
final readonly class Language
{
    public const string DIGITS_LATIN = 'latn';
    public const string DIGITS_ARABIC = 'arab';
    public const string CALENDAR_GREGORIAN = 'gregorian';
    public const string CALENDAR_HIJRI = 'islamic-umalqura';

    public function __construct(
        public string $code,
        public string $locale,
        public string $name,
        public string $nativeName,
        public string $direction,
        public string $urlPrefix,
        public bool $isDefault,
        public bool $isEnabled,
        public ?string $dateFormat,
        public string $digits,
        public string $calendar,
        public int $sort,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        return new self(
            Row::string($row, 'code'),
            Row::string($row, 'locale'),
            Row::string($row, 'name'),
            Row::string($row, 'native_name'),
            Row::string($row, 'direction'),
            Row::string($row, 'url_prefix'),
            Row::bool($row, 'is_default'),
            Row::bool($row, 'is_enabled'),
            Row::nullableString($row, 'date_format'),
            Row::string($row, 'digits'),
            Row::string($row, 'calendar'),
            Row::int($row, 'sort'),
        );
    }

    public function isRtl(): bool
    {
        return $this->direction === 'rtl';
    }

    /**
     * The ICU locale with this language's digits and calendar, e.g.
     * "ar@numbers=latn;calendar=islamic-umalqura".
     */
    public function icuLocale(): string
    {
        return self::icu($this->locale, $this->digits, $this->calendar);
    }

    public static function icu(string $locale, string $digits, string $calendar): string
    {
        $keywords = ['numbers=' . $digits];
        if ($calendar !== self::CALENDAR_GREGORIAN) {
            $keywords[] = 'calendar=' . $calendar;
        }

        return $locale . '@' . implode(';', $keywords);
    }
}
