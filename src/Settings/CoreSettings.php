<?php

declare(strict_types=1);

namespace Cms\Settings;

/**
 * Core setting names, so callers do not repeat string literals.
 */
final class CoreSettings
{
    public const string SITE = 'core.site';

    private function __construct() {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::SITE, 'name', SettingType::String, 'CMS'),
            new SettingDefinition(self::SITE, 'base_url', SettingType::Url, 'http://localhost'),
            new SettingDefinition(self::SITE, 'default_language', SettingType::LanguageCode, 'en'),
            new SettingDefinition(self::SITE, 'languages', SettingType::LanguageList, ['en']),
            new SettingDefinition(self::SITE, 'timezone', SettingType::Timezone, 'UTC'),
            new SettingDefinition(self::SITE, 'active_theme', SettingType::Slug, 'default'),
        ];
    }
}
