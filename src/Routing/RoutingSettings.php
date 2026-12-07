<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;

/**
 * URL and reading settings (ADR-027).
 */
final class RoutingSettings
{
    public const string ROUTING = 'core.routing';
    public const string READING = 'core.reading';
    public const int MAX_PER_PAGE = 50;

    private function __construct() {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::ROUTING, 'prefix_default_language', SettingType::Boolean, false),
            new SettingDefinition(self::READING, 'front_page', SettingType::Uuid, ''),
            new SettingDefinition(self::READING, 'per_page', SettingType::Integer, 10),
        ];
    }
}
