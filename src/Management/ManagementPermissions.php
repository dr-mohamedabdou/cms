<?php

declare(strict_types=1);

namespace Cms\Management;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * @internal
 */
final class ManagementPermissions
{
    /** Pair, confirm and unpair central platforms. */
    public const string MANAGE = 'system.management';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Pair the site with a central management platform', 'ar' => 'ربط الموقع بمنصة إدارة مركزية'], true, []),
        ];
    }
}
