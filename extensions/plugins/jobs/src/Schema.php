<?php

declare(strict_types=1);

namespace CmsJobs;

/**
 * The module's content model (ADR-038): the job type with its open and
 * closed archive views, the job category taxonomy and the job details
 * field group. Defined again on upgrade.
 */
final class Schema
{
    public const string TYPE = 'job';

    public const string TAXONOMY = 'job_category';

    public const string GROUP = 'job_details';

    /** Employment types, as schema.org JobPosting names them. */
    public const array EMPLOYMENT = [
        'full_time' => ['FULL_TIME', 'Full time', 'دوام كامل'],
        'part_time' => ['PART_TIME', 'Part time', 'دوام جزئي'],
        'contract' => ['CONTRACTOR', 'Contract', 'عقد'],
        'temporary' => ['TEMPORARY', 'Temporary', 'مؤقت'],
        'internship' => ['INTERN', 'Internship', 'تدريب'],
        'volunteer' => ['VOLUNTEER', 'Volunteer', 'تطوع'],
    ];

    /** Open: closing now or later, or no closing date. */
    public const array OPEN = ['closes' => ['gte' => 'now', 'or_none' => true]];

    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function type(): array
    {
        return [
            'key' => self::TYPE,
            'name' => ['en' => 'Vacancy', 'ar' => 'وظيفة'],
            'name_plural' => ['en' => 'Vacancies', 'ar' => 'الوظائف'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'jobs', 'ar' => 'wazaif'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'open', 'label' => ['en' => 'Open', 'ar' => 'المتاحة'], 'where' => self::OPEN, 'sort' => 'closes'],
                ['key' => 'closed', 'label' => ['en' => 'Closed', 'ar' => 'المغلقة'], 'where' => ['closes' => ['lt' => 'now']], 'sort' => '-closes'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function taxonomy(): array
    {
        return [
            'key' => self::TAXONOMY,
            'name' => ['en' => 'Job categories', 'ar' => 'تصنيفات الوظائف'],
            'hierarchical' => '0',
            'types' => [self::TYPE],
            'url_base' => ['en' => 'job-category', 'ar' => 'tasnif-wazaif'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        $field = static fn(string $key, string $type, string $en, string $ar, array $extra = []): array => ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;
        $options = [];
        foreach (self::EMPLOYMENT as $value => [, $en, $ar]) {
            $options[] = ['value' => $value, 'label' => ['en' => $en, 'ar' => $ar]];
        }

        return [
            'key' => self::GROUP,
            'name' => ['en' => 'Vacancy details', 'ar' => 'تفاصيل الوظيفة'],
            'types' => [self::TYPE],
            'position' => 'main',
            'fields' => [
                $field('closes', 'datetime', 'Applications close', 'آخر موعد للتقديم', ['indexed' => '1', 'translatable' => '0', 'help' => ['en' => 'In the site\'s time zone. Leave empty to keep the vacancy open until you close it.', 'ar' => 'بتوقيت الموقع. اتركه فارغًا لتبقى الوظيفة متاحة حتى تغلقها.']]),
                $field('employment', 'select', 'Type', 'نوع الوظيفة', ['indexed' => '1', 'translatable' => '0', 'config' => ['options' => $options]]),
                $field('location', 'text', 'Location', 'مكان العمل', ['config' => ['max_length' => 191]]),
                $field('remote', 'boolean', 'Remote work possible', 'يمكن العمل عن بُعد', ['indexed' => '1', 'translatable' => '0']),
                $field('salary', 'text', 'Salary', 'الراتب', ['config' => ['max_length' => 191], 'help' => ['en' => 'As you want it shown, or leave empty.', 'ar' => 'كما تريد أن يظهر، أو اتركه فارغًا.']]),
                $field('reference', 'text', 'Reference', 'الرقم المرجعي', ['translatable' => '0', 'config' => ['max_length' => 64]]),
                $field('apply', 'link', 'How to apply', 'طريقة التقديم', ['help' => ['en' => 'A link or an e-mail address (mailto:). Or place a form from the forms module in the content.', 'ar' => 'رابط أو عنوان بريد (mailto:). أو ضع نموذجًا من وحدة النماذج في المحتوى.']]),
            ],
        ];
    }
}
