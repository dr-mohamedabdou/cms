<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Settings\SettingDefinition;
use Cms\Settings\SettingType;

/**
 * @internal
 */
final class SearchSettings
{
    public const string NAMESPACE = 'core.search';

    private function __construct() {}

    /**
     * @return list<SettingDefinition>
     */
    public static function definitions(): array
    {
        return [
            new SettingDefinition(self::NAMESPACE, 'backend', SettingType::String, DatabaseBackend::KEY),
        ];
    }
}
