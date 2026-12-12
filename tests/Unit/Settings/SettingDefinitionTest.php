<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Settings;

use Cms\Contracts\Validation\ValidationException;
use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingsRegistry;
use Cms\Settings\SettingType;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(SettingDefinition::class)]
#[CoversClass(SettingsRegistry::class)]
final class SettingDefinitionTest extends TestCase
{
    /**
     * @return iterable<string, array{SettingType, mixed, mixed}>
     */
    public static function validValues(): iterable
    {
        yield 'string is trimmed' => [SettingType::String, '  بوابة  ', 'بوابة'];
        yield 'url trailing slash removed' => [SettingType::Url, 'https://example.gov/portal/', 'https://example.gov/portal'];
        yield 'language' => [SettingType::LanguageCode, 'ar', 'ar'];
        yield 'language list deduplicated' => [SettingType::LanguageList, ['ar', 'en', 'ar'], ['ar', 'en']];
        yield 'timezone' => [SettingType::Timezone, 'Asia/Riyadh', 'Asia/Riyadh'];
        yield 'slug' => [SettingType::Slug, 'gov-theme', 'gov-theme'];
        yield 'email' => [SettingType::Email, ' admin@example.gov ', 'admin@example.gov'];
        yield 'boolean' => [SettingType::Boolean, false, false];
        yield 'text may be empty' => [SettingType::Text, '  ', ''];
        yield 'text keeps line breaks' => [SettingType::Text, " a\r\nb ", "a\nb"];
    }

    #[DataProvider('validValues')]
    public function testValidValuesAreNormalized(SettingType $type, mixed $input, mixed $expected): void
    {
        self::assertSame($expected, (new SettingDefinition('core.test', 'value', $type))->normalize($input));
    }

    /**
     * @return iterable<string, array{SettingType, mixed}>
     */
    public static function invalidValues(): iterable
    {
        yield 'empty string' => [SettingType::String, '   '];
        yield 'control characters' => [SettingType::String, "a\x07b"];
        yield 'javascript url' => [SettingType::Url, 'javascript:alert(1)'];
        yield 'url with credentials' => [SettingType::Url, 'https://user:pass@example.gov'];
        yield 'url with query' => [SettingType::Url, 'https://example.gov/?x=1'];
        yield 'bad language' => [SettingType::LanguageCode, 'Arabic'];
        yield 'empty language list' => [SettingType::LanguageList, []];
        yield 'bad timezone' => [SettingType::Timezone, 'Mars/Base'];
        yield 'bad slug' => [SettingType::Slug, '../theme'];
        yield 'integer as string' => [SettingType::Integer, '5'];
        yield 'text with a tab' => [SettingType::Text, "a\tb"];
        yield 'text too long' => [SettingType::Text, str_repeat('a', 192)];
        yield 'text not a string' => [SettingType::Text, ['a']];
    }

    #[DataProvider('invalidValues')]
    public function testInvalidValuesAreRejected(SettingType $type, mixed $input): void
    {
        $this->expectException(ValidationException::class);
        (new SettingDefinition('core.test', 'value', $type))->normalize($input);
    }

    public function testRegistryRejectsUnknownAndDuplicateSettings(): void
    {
        $registry = new SettingsRegistry([new SettingDefinition('core.site', 'name', SettingType::String)]);
        self::assertSame('core.site.name', $registry->get('core.site', 'name')->id());
        self::assertCount(1, $registry->inNamespace('core.site'));

        try {
            $registry->get('core.site', 'missing');
            self::fail('Unknown settings must be rejected');
        } catch (ValidationException $e) {
            self::assertSame(['missing' => 'validation.unknown_setting'], $e->errors);
        }

        $this->expectException(\LogicException::class);
        $registry->define(new SettingDefinition('core.site', 'name', SettingType::String));
    }
}
