<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\I18n;

use Cms\I18n\Language;
use Cms\I18n\LocaleFormatter;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(LocaleFormatter::class)]
#[CoversClass(Language::class)]
final class LocaleFormatterTest extends TestCase
{
    private \DateTimeImmutable $moment;

    protected function setUp(): void
    {
        // 2026-12-06 21:30 UTC is 2026-12-07 00:30 in Riyadh (UTC+3).
        $this->moment = new \DateTimeImmutable('2026-12-06 21:30:00', new \DateTimeZone('UTC'));
    }

    public function testIcuLocaleCarriesDigitsAndCalendarKeywords(): void
    {
        self::assertSame('ar@numbers=arab', Language::icu('ar', Language::DIGITS_ARABIC, Language::CALENDAR_GREGORIAN));
        self::assertSame('ar_SA@numbers=latn;calendar=islamic-umalqura', Language::icu('ar_SA', Language::DIGITS_LATIN, Language::CALENDAR_HIJRI));
    }

    public function testArabicIndicDigits(): void
    {
        $arabic = new LocaleFormatter('ar@numbers=arab', 'UTC');
        $latin = new LocaleFormatter('ar@numbers=latn', 'UTC');

        self::assertSame('١٢٣', $arabic->number(123));
        self::assertSame('123', $latin->number(123));
        self::assertMatchesRegularExpression('/[٠-٩]/u', $arabic->date($this->moment));
        self::assertDoesNotMatchRegularExpression('/[0-9]/', $arabic->date($this->moment));
    }

    public function testDatesAreShownInTheConfiguredTimezoneAndIsoIsUtc(): void
    {
        $formatter = new LocaleFormatter('en@numbers=latn', 'Asia/Riyadh', 'yyyy-MM-dd');

        self::assertSame('2026-12-07', $formatter->date($this->moment));
        self::assertSame('2026-12-07 12:30 AM', str_replace("\u{202F}", ' ', $formatter->dateTime($this->moment)));
        self::assertSame('2026-12-06T21:30:00Z', $formatter->iso($this->moment->setTimezone(new \DateTimeZone('Asia/Riyadh'))));
        self::assertSame('', $formatter->date(null));
    }

    public function testHijriCalendar(): void
    {
        // 6 December 2026 is 26 Jumada al-Thani 1448 AH (Umm al-Qura).
        $hijri = new LocaleFormatter('en@numbers=latn;calendar=islamic-umalqura', 'UTC', 'd M y');
        $gregorian = new LocaleFormatter('en@numbers=latn', 'UTC', 'd M y');

        self::assertSame('6 12 2026', $gregorian->date($this->moment));
        self::assertMatchesRegularExpression('/^\d{1,2} 6 1448$/D', $hijri->date($this->moment));
    }

    public function testNumberDecimals(): void
    {
        self::assertSame('1,234,567.5', (new LocaleFormatter('en@numbers=latn', 'UTC'))->number(1234567.5, 1));
        self::assertSame('1,234,568', (new LocaleFormatter('en@numbers=latn', 'UTC'))->number(1234567.5));
    }
}
