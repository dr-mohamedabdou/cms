<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

/**
 * The built-in roles (SECURITY.md §5). They cannot be deleted. The Super
 * Administrator holds every permission implicitly and requires 2FA by default.
 */
final class SystemRoles
{
    public const string SUPER_ADMIN = 'super_admin';
    public const string ADMINISTRATOR = 'administrator';
    public const string EDITOR = 'editor';
    public const string AUTHOR = 'author';
    public const string CONTRIBUTOR = 'contributor';
    public const string VIEWER = 'viewer';

    private function __construct() {}

    /**
     * @return array<string, array{name: array<string, string>, description: array<string, string>, requires_2fa: bool}>
     */
    public static function definitions(): array
    {
        return [
            self::SUPER_ADMIN => [
                'name' => ['en' => 'Super Administrator', 'ar' => 'المسؤول الأعلى'],
                'description' => ['en' => 'Full access, including system settings and other administrators.', 'ar' => 'صلاحيات كاملة، بما فيها إعدادات النظام والمسؤولين الآخرين.'],
                'requires_2fa' => true,
            ],
            self::ADMINISTRATOR => [
                'name' => ['en' => 'Administrator', 'ar' => 'مسؤول'],
                'description' => ['en' => 'Manages the site, its users and its settings.', 'ar' => 'يدير الموقع ومستخدميه وإعداداته.'],
                'requires_2fa' => false,
            ],
            self::EDITOR => [
                'name' => ['en' => 'Editor', 'ar' => 'محرر'],
                'description' => ['en' => 'Reviews and publishes everyone\'s content.', 'ar' => 'يراجع محتوى الجميع وينشره.'],
                'requires_2fa' => false,
            ],
            self::AUTHOR => [
                'name' => ['en' => 'Author', 'ar' => 'كاتب'],
                'description' => ['en' => 'Writes and publishes their own content.', 'ar' => 'يكتب محتواه الخاص وينشره.'],
                'requires_2fa' => false,
            ],
            self::CONTRIBUTOR => [
                'name' => ['en' => 'Contributor', 'ar' => 'مساهم'],
                'description' => ['en' => 'Writes content for review.', 'ar' => 'يكتب محتوى للمراجعة.'],
                'requires_2fa' => false,
            ],
            self::VIEWER => [
                'name' => ['en' => 'Viewer', 'ar' => 'مُطّلع'],
                'description' => ['en' => 'Read-only access to the administration.', 'ar' => 'اطلاع على لوحة الإدارة دون تعديل.'],
                'requires_2fa' => false,
            ],
        ];
    }

    public static function isSystem(string $slug): bool
    {
        return array_key_exists($slug, self::definitions());
    }
}
