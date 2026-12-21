<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Contracts\Auth\PermissionDefinition;

/**
 * Content permissions (ADR-025). Global keys cover viewing, purging and the
 * schema screens. Each content type also has six keys of its own,
 * `content.{type}.{action}`: `create` (which also allows editing one's own
 * items), `edit_any`, `publish_own`, `publish_any`, `delete_own` and
 * `delete_any`. The core types are listed here; admin-defined types register
 * theirs when they are created.
 */
final class ContentPermissions
{
    public const string VIEW = 'content.view';
    public const string PURGE = 'content.purge';
    public const string TAXONOMIES_MANAGE = 'taxonomies.manage';
    public const string TYPES_MANAGE = 'content_types.manage';
    /** Add or change html blocks (ADR-032). */
    public const string HTML_RAW = 'content.html_raw';
    /** Give content to another owner (ADR-035). */
    public const string TRANSFER = 'content.transfer';

    public const string CREATE = 'create';
    public const string EDIT_ANY = 'edit_any';
    public const string PUBLISH_OWN = 'publish_own';
    public const string PUBLISH_ANY = 'publish_any';
    public const string DELETE_OWN = 'delete_own';
    public const string DELETE_ANY = 'delete_any';

    /** Type keys that would clash with the global content.* keys. */
    public const array RESERVED_TYPE_KEYS = ['view', 'purge', 'html_raw', 'transfer'];

    /** @var list<string> */
    public const array CORE_TYPES = ['page', 'post', 'reusable_block'];

    private function __construct() {}

    public static function forType(string $type, string $action): string
    {
        return 'content.' . $type . '.' . $action;
    }

    /**
     * @return list<PermissionDefinition>
     */
    public static function definitions(): array
    {
        $staff = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR, SystemRoles::AUTHOR, SystemRoles::CONTRIBUTOR, SystemRoles::VIEWER];
        $definitions = [
            new PermissionDefinition(self::VIEW, ['en' => 'View content in the administration', 'ar' => 'عرض المحتوى في لوحة الإدارة'], false, $staff),
            new PermissionDefinition(self::PURGE, ['en' => 'Permanently delete content from the trash', 'ar' => 'حذف المحتوى من سلة المهملات نهائيًا'], true, [SystemRoles::ADMINISTRATOR]),
            new PermissionDefinition(self::TAXONOMIES_MANAGE, ['en' => 'Manage categories, tags and other terms', 'ar' => 'إدارة التصنيفات والوسوم والمصطلحات الأخرى'], false, [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR]),
            new PermissionDefinition(self::TYPES_MANAGE, ['en' => 'Manage content types and field groups', 'ar' => 'إدارة أنواع المحتوى ومجموعات الحقول'], true, [SystemRoles::ADMINISTRATOR]),
            new PermissionDefinition(self::TRANSFER, ['en' => 'Give content to another owner', 'ar' => 'نقل ملكية المحتوى إلى مستخدم آخر'], true, [SystemRoles::ADMINISTRATOR]),
            new PermissionDefinition(self::HTML_RAW, ['en' => 'Add and change HTML blocks (the HTML is sanitized)', 'ar' => 'إضافة كتل HTML وتعديلها (تُنقّى الشيفرة)'], true, [SystemRoles::ADMINISTRATOR]),
        ];
        $names = [
            'page' => ['en' => 'pages', 'ar' => 'الصفحات'],
            'post' => ['en' => 'posts', 'ar' => 'المقالات'],
            'reusable_block' => ['en' => 'reusable blocks', 'ar' => 'الكتل القابلة لإعادة الاستخدام'],
        ];
        foreach ($names as $type => $plural) {
            array_push($definitions, ...self::typeDefinitions($type, $plural));
        }

        return $definitions;
    }

    /**
     * The six permissions of one content type, with the ADR-025 default roles.
     *
     * @param array<string, string> $plural locale => plural type name, lower case
     *
     * @return list<PermissionDefinition>
     */
    public static function typeDefinitions(string $type, array $plural): array
    {
        $en = $plural['en'] ?? $type;
        $ar = $plural['ar'] ?? $en;
        $editors = [SystemRoles::ADMINISTRATOR, SystemRoles::EDITOR];
        $authors = [...$editors, SystemRoles::AUTHOR];
        $contributors = [...$authors, SystemRoles::CONTRIBUTOR];

        return [
            new PermissionDefinition(self::forType($type, self::CREATE), ['en' => "Create {$en} and edit their own", 'ar' => "إنشاء {$ar} وتعديل ما أنشأه"], false, $contributors),
            new PermissionDefinition(self::forType($type, self::EDIT_ANY), ['en' => "Edit anyone's {$en}", 'ar' => "تعديل {$ar} التي يملكها الآخرون"], false, $editors),
            new PermissionDefinition(self::forType($type, self::PUBLISH_OWN), ['en' => "Publish their own {$en}", 'ar' => "نشر {$ar} التي يملكها"], false, $authors),
            new PermissionDefinition(self::forType($type, self::PUBLISH_ANY), ['en' => "Publish, approve and reject anyone's {$en}", 'ar' => "نشر {$ar} واعتمادها ورفضها لأي مالك"], false, $editors),
            new PermissionDefinition(self::forType($type, self::DELETE_OWN), ['en' => "Move their own {$en} to the trash", 'ar' => "نقل {$ar} التي يملكها إلى سلة المهملات"], false, $authors),
            new PermissionDefinition(self::forType($type, self::DELETE_ANY), ['en' => "Move anyone's {$en} to the trash and restore them", 'ar' => "نقل {$ar} لأي مالك إلى سلة المهملات واستعادتها"], false, $editors),
        ];
    }
}
