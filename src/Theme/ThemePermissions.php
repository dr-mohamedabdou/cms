<?php

declare(strict_types=1);

namespace Cms\Theme;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Theme permissions (ADR-027).
 */
final class ThemePermissions
{
    public const string MANAGE = 'themes.manage';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Activate themes and change theme settings', 'ar' => 'تفعيل القوالب وتغيير إعداداتها'], true, [SystemRoles::ADMINISTRATOR]),
        ];
    }
}
