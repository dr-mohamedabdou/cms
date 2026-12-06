<?php

declare(strict_types=1);

namespace Cms\Settings;

/**
 * Service-provider capability: declares setting definitions.
 */
interface SettingsProviderInterface
{
    /**
     * @return list<SettingDefinition>
     */
    public function settings(): array;
}
