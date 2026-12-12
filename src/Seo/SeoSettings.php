<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;

/**
 * Site-wide SEO settings (ADR-028), edited on /admin/settings/seo.
 */
final class SeoSettings
{
    public const string NAMESPACE = 'core.seo';
    public const array ORGANIZATION_TYPES = ['Organization', 'Corporation', 'GovernmentOrganization', 'NGO', 'EducationalOrganization'];
    public const int MAX_PROFILES = 10;
    public const int MAX_ROBOTS = 2000;

    private function __construct() {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::NAMESPACE, 'organization_name', SettingType::Text, ''),
            new SettingDefinition(self::NAMESPACE, 'organization_type', SettingType::String, 'Organization', 64),
            new SettingDefinition(self::NAMESPACE, 'organization_logo', SettingType::Uuid, ''),
            new SettingDefinition(self::NAMESPACE, 'profiles', SettingType::Json, []),
            new SettingDefinition(self::NAMESPACE, 'default_image', SettingType::Uuid, ''),
            new SettingDefinition(self::NAMESPACE, 'discourage_indexing', SettingType::Boolean, false),
            new SettingDefinition(self::NAMESPACE, 'robots_extra', SettingType::Text, '', self::MAX_ROBOTS),
        ];
    }
}
