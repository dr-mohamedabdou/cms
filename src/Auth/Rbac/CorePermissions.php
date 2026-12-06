<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Permissions the core defines. Later phases add their own.
 */
final class CorePermissions
{
    public const string ADMIN_ACCESS = 'admin.access';
    public const string USERS_VIEW = 'users.view';
    public const string USERS_MANAGE = 'users.manage';
    public const string USERS_MANAGE_ROLES = 'users.manage_roles';
    public const string ROLES_MANAGE = 'roles.manage';
    public const string SETTINGS_MANAGE = 'system.settings.manage';
    public const string IDENTITY_MANAGE = 'system.identity.manage';
    public const string AUDIT_READ = 'audit.read';
    public const string LANGUAGES_MANAGE = 'languages.manage';

    private function __construct() {}

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $staff = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER];
        $admin = [SystemRoles::ADMINISTRATOR];

        return [
            new PermissionDefinition(self::ADMIN_ACCESS, ['en' => 'Sign in to the administration', 'ar' => 'الدخول إلى لوحة الإدارة'], false, $staff),
            new PermissionDefinition(self::USERS_VIEW, ['en' => 'View users', 'ar' => 'عرض المستخدمين'], false, $admin),
            new PermissionDefinition(self::USERS_MANAGE, ['en' => 'Create, edit, suspend and unlock users', 'ar' => 'إنشاء المستخدمين وتعديلهم وإيقافهم وفك قفلهم'], false, $admin),
            new PermissionDefinition(self::USERS_MANAGE_ROLES, ['en' => 'Change users\' roles', 'ar' => 'تغيير أدوار المستخدمين'], true, $admin),
            new PermissionDefinition(self::ROLES_MANAGE, ['en' => 'Create and edit roles and their permissions', 'ar' => 'إنشاء الأدوار وتعديل صلاحياتها'], true, []),
            new PermissionDefinition(self::SETTINGS_MANAGE, ['en' => 'Change site settings', 'ar' => 'تغيير إعدادات الموقع'], false, $admin),
            new PermissionDefinition(self::IDENTITY_MANAGE, ['en' => 'Manage the installation identity and keys', 'ar' => 'إدارة هوية التثبيت ومفاتيحه'], true, []),
            new PermissionDefinition(self::AUDIT_READ, ['en' => 'Read the audit log', 'ar' => 'قراءة سجل التدقيق'], false, $admin),
            new PermissionDefinition(self::LANGUAGES_MANAGE, ['en' => 'Add and configure languages', 'ar' => 'إضافة اللغات وضبطها'], false, $admin),
        ];
    }
}
