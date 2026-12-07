<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Menu and widget permissions (ADR-027).
 */
final class MenuPermissions
{
    public const string MANAGE = 'menus.manage';
    public const string WIDGETS = 'widgets.manage';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $editors = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR];

        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Manage menus and their theme locations', 'ar' => 'إدارة القوائم ومواضعها في القالب'], false, $editors),
            new PermissionDefinition(self::WIDGETS, ['en' => 'Manage the blocks in theme regions', 'ar' => 'إدارة الكتل في مناطق القالب'], false, $editors),
        ];
    }
}
