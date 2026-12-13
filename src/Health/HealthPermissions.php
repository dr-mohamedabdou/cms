<?php

declare(strict_types=1);

namespace Cms\Health;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * @internal
 */
final class HealthPermissions
{
    public const string VIEW = 'system.health';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::VIEW, ['en' => 'View the site health checks', 'ar' => 'عرض فحوص سلامة الموقع'], false, []),
        ];
    }
}
