<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * @internal
 */
final class BackupPermissions
{
    /** Create, download, delete and restore backups, and change the backup schedule. */
    public const string MANAGE = 'system.backups';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        return [
            new PermissionDefinition(self::MANAGE, ['en' => 'Create, download and restore backups', 'ar' => 'إنشاء النسخ الاحتياطية وتنزيلها واستعادتها'], true, []),
        ];
    }
}
