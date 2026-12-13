<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * @internal
 */
final class UpdatePermissions
{
    public const string MANAGE = 'system.updates';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Apply and roll back core updates', 'ar' => 'تطبيق تحديثات النواة والتراجع عنها'], true, []),
        ];
    }
}
