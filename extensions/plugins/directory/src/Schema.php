<?php

declare(strict_types=1);

namespace CmsDirectory;

/**
 * The module's content model (ADR-039): people and departments (units),
 * each with an indexed field group. Defined again on upgrade, so a change
 * here reaches installed sites.
 */
final class Schema
{
    public const string PERSON = 'person';

    public const string UNIT = 'unit';

    public const string PERSON_GROUP = 'person_details';

    public const string UNIT_GROUP = 'unit_details';

    /** Contact fields: shown only when the site allows it, and never in the search index. */
    public const array CONTACT = ['email', 'phone'];

    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function person(): array
    {
        return [
            'key' => self::PERSON,
            'name' => ['en' => 'Person', 'ar' => 'موظف'],
            'name_plural' => ['en' => 'People', 'ar' => 'الموظفون'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'people', 'ar' => 'afrad'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'az', 'label' => ['en' => 'A to Z', 'ar' => 'أبجديًا'], 'where' => [], 'sort' => 'sort_name'],
            ],
        ];
    }

    /**
     * Departments form a tree: a unit's parent is the unit it belongs to.
     *
     * @return array<string, mixed>
     */
    public static function unit(): array
    {
        return [
            'key' => self::UNIT,
            'name' => ['en' => 'Department', 'ar' => 'إدارة'],
            'name_plural' => ['en' => 'Departments', 'ar' => 'الإدارات'],
            'routable' => '1',
            'has_archive' => '1',
            'hierarchical' => '1',
            'url_base' => ['en' => 'units', 'ar' => 'wahadat'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'parent', 'menu_order'],
            'workflow' => 'editorial',
        ];
    }

    /**
     * The sort name, department and head switch are indexed: the directory
     * lists, filters and finds heads by them. Contact details are left out
     * of the search index ("search": false), since a site may hide them.
     *
     * @return array<string, mixed>
     */
    public static function personFields(): array
    {
        $field = static fn(string $key, string $type, string $en, string $ar, array $extra = []): array => ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;

        return [
            'key' => self::PERSON_GROUP,
            'name' => ['en' => 'Profile', 'ar' => 'الملف الشخصي'],
            'types' => [self::PERSON],
            'position' => 'main',
            'fields' => [
                $field('sort_name', 'text', 'Sort name', 'اسم الترتيب', ['required' => '1', 'indexed' => '1', 'config' => ['max_length' => 120], 'help' => ['en' => 'Family name first, for example "Haddad, Nadia". The directory is in this order, and its letters use the first letter.', 'ar' => 'اسم العائلة أولًا، مثل «حداد، نادية» ودون «ال» التعريف. يُرتب الدليل بهذا الاسم، وتُعتمد حروفه على أول حرف فيه.']]),
                $field('position', 'text', 'Position', 'المسمى الوظيفي', ['config' => ['max_length' => 191]]),
                $field('unit', 'relation', 'Department', 'الإدارة', ['indexed' => '1', 'config' => ['types' => [self::UNIT], 'max' => 1]]),
                $field('head', 'boolean', 'Head of this department', 'رئيس هذه الإدارة', ['indexed' => '1', 'translatable' => '0', 'help' => ['en' => 'Shown as the head on the department\'s page and in the organization chart.', 'ar' => 'يظهر رئيسًا في صفحة الإدارة وفي الهيكل التنظيمي.']]),
                $field('manager', 'relation', 'Reports to', 'يتبع', ['indexed' => '1', 'config' => ['types' => [self::PERSON], 'max' => 1]]),
                $field('email', 'text', 'E-mail', 'البريد الإلكتروني', ['translatable' => '0', 'config' => ['max_length' => 191, 'search' => false], 'help' => ['en' => 'A work address. Shown only if the directory settings allow it.', 'ar' => 'عنوان العمل. لا يظهر إلا إذا سمحت إعدادات الدليل بذلك.']]),
                $field('phone', 'text', 'Phone', 'الهاتف', ['translatable' => '0', 'config' => ['max_length' => 40, 'search' => false], 'help' => ['en' => 'A work number, such as +20 2 1234 5678. Shown only if the directory settings allow it.', 'ar' => 'رقم العمل، مثل ‎+20 2 1234 5678. لا يظهر إلا إذا سمحت إعدادات الدليل بذلك.']]),
                $field('office', 'text', 'Office', 'المكتب', ['config' => ['max_length' => 191]]),
                $field('photo', 'media', 'Photo', 'الصورة', ['translatable' => '0', 'config' => ['kinds' => ['image']], 'help' => ['en' => 'Give the image alternative text in the media library.', 'ar' => 'أضف للصورة نصًا بديلًا في مكتبة الوسائط.']]),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function unitFields(): array
    {
        $field = static fn(string $key, string $type, string $en, string $ar, array $extra = []): array => ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;

        return [
            'key' => self::UNIT_GROUP,
            'name' => ['en' => 'Department details', 'ar' => 'تفاصيل الإدارة'],
            'types' => [self::UNIT],
            'position' => 'main',
            'fields' => [
                $field('short_name', 'text', 'Short name', 'الاسم المختصر', ['config' => ['max_length' => 60], 'help' => ['en' => 'An abbreviation, for example "HR".', 'ar' => 'اختصار، مثل «م.ب».']]),
                $field('email', 'text', 'E-mail', 'البريد الإلكتروني', ['translatable' => '0', 'config' => ['max_length' => 191]]),
                $field('phone', 'text', 'Phone', 'الهاتف', ['translatable' => '0', 'config' => ['max_length' => 40]]),
                $field('location', 'textarea', 'Location', 'الموقع', ['config' => ['max_length' => 500]]),
            ],
        ];
    }
}
