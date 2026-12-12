<?php

declare(strict_types=1);

namespace Cms\Extension;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * @internal
 */
final class ExtensionPermissions
{
    /** Install, activate, upgrade and remove plugins and packs; Super Administrators only (SECURITY.md §8.2). */
    public const string MANAGE = 'extensions.manage';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Install and manage extensions and starter packs', 'ar' => 'تثبيت الإضافات والحزم الجاهزة وإدارتها'], dangerous: true),
        ];
    }
}
