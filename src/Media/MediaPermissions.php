<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Media permissions (ADR-026).
 */
final class MediaPermissions
{
    public const string VIEW = 'media.view';
    public const string UPLOAD = 'media.upload';
    public const string EDIT_ANY = 'media.edit_any';
    public const string DELETE = 'media.delete';
    public const string PRIVATE = 'media.private';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $staff = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER];
        $writers = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR];
        $editors = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR];

        return [
            new PermissionDefinition(self::VIEW, ['en' => 'Browse the media library', 'ar' => 'تصفح مكتبة الوسائط'], false, $staff),
            new PermissionDefinition(self::UPLOAD, ['en' => 'Upload media, and edit or delete own unused uploads', 'ar' => 'رفع الوسائط وتعديل الملفات التي رفعها المستخدم أو حذفها إن لم تكن مستخدمة'], false, $writers),
            new PermissionDefinition(self::EDIT_ANY, ['en' => 'Edit any media and manage media folders', 'ar' => 'تعديل أي ملف وسائط وإدارة مجلدات الوسائط'], false, $editors),
            new PermissionDefinition(self::DELETE, ['en' => 'Delete any unused media', 'ar' => 'حذف أي ملف وسائط غير مستخدم'], true, $editors),
            new PermissionDefinition(self::PRIVATE, ['en' => 'Upload and download private files', 'ar' => 'رفع الملفات الخاصة وتنزيلها'], true, $editors),
        ];
    }
}
