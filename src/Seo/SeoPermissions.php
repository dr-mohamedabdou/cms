<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * SEO permissions (ADR-028). The site SEO settings use system.settings.manage.
 */
final class SeoPermissions
{
    public const string REDIRECTS = 'redirects.manage';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::REDIRECTS, ['en' => 'Manage redirects', 'ar' => 'إدارة إعادات التوجيه'], false, [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR]),
        ];
    }
}
