<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\I18n;

use Cms\Foundation\Paths;
use Cms\I18n\LocalizedTranslator;
use Cms\I18n\Translator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Translator::class)]
#[CoversClass(LocalizedTranslator::class)]
final class TranslatorTest extends TestCase
{
    private Translator $translator;

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 3);
        $this->translator = new Translator(Paths::detect($root, $root . '/public', $root));
    }

    public function testTranslatesWithIcuParametersAndFallsBack(): void
    {
        self::assertSame('PHP extension zip is missing.', $this->translator->translate('req.ext.missing', ['extension' => 'zip'], 'en'));
        self::assertStringContainsString('zip', $this->translator->translate('req.ext.missing', ['extension' => 'zip'], 'ar'));
        self::assertSame('Skip to main content', $this->translator->translate('a11y.skip_to_content', [], 'fr'), 'Unknown locales fall back to English');
        self::assertSame('no.such.key', $this->translator->translate('no.such.key', [], 'ar'));
        self::assertFalse($this->translator->supports('../en'));
    }

    public function testLocaleDirection(): void
    {
        self::assertSame('rtl', (new LocalizedTranslator($this->translator, 'ar'))->dir());
        self::assertSame('ltr', (new LocalizedTranslator($this->translator, 'en'))->dir());
        self::assertSame('الموقع', (new LocalizedTranslator($this->translator, 'ar'))->t('install.site'));
    }

    public function testArabicAndEnglishCatalogsHaveTheSameKeys(): void
    {
        $root = dirname(__DIR__, 3) . '/resources/lang';
        $en = require $root . '/en/messages.php';
        $ar = require $root . '/ar/messages.php';
        self::assertIsArray($en);
        self::assertIsArray($ar);
        self::assertSame([], array_diff_key($en, $ar), 'Keys missing from the Arabic catalog');
        self::assertSame([], array_diff_key($ar, $en), 'Keys missing from the English catalog');

        foreach ($ar as $key => $message) {
            self::assertIsString($message);
            self::assertNotFalse(\MessageFormatter::create('ar', $message), 'Invalid ICU pattern: ' . $key);
        }
    }
}
