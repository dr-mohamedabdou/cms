<?php

declare(strict_types=1);

namespace CmsEvents;

/**
 * The module's content model (ADR-038): the event type with its archive
 * views, the event category taxonomy and the event details field group.
 * Defined again on upgrade, so a change here reaches installed sites.
 */
final class Schema
{
    public const string TYPE = 'event';

    public const string TAXONOMY = 'event_category';

    public const string GROUP = 'event_details';

    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function type(): array
    {
        return [
            'key' => self::TYPE,
            'name' => ['en' => 'Event', 'ar' => 'فعالية'],
            'name_plural' => ['en' => 'Events', 'ar' => 'الفعاليات'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'events', 'ar' => 'faaliyat'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'upcoming', 'label' => ['en' => 'Upcoming', 'ar' => 'القادمة'], 'where' => ['end' => ['gte' => 'now']], 'sort' => 'start'],
                ['key' => 'past', 'label' => ['en' => 'Past', 'ar' => 'السابقة'], 'where' => ['end' => ['lt' => 'now']], 'sort' => '-start'],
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
            'name' => ['en' => 'Event categories', 'ar' => 'تصنيفات الفعاليات'],
            'hierarchical' => '0',
            'types' => [self::TYPE],
            'url_base' => ['en' => 'event-category', 'ar' => 'tasnif-faaliyat'],
        ];
    }

    /**
     * Start and end are required and indexed: listings compare the end with
     * the current time and order by the start. They are not translatable, so
     * every translation of an event keeps the same times.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        $field = static fn(string $key, string $type, string $en, string $ar, array $extra = []): array => ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;

        return [
            'key' => self::GROUP,
            'name' => ['en' => 'Event details', 'ar' => 'تفاصيل الفعالية'],
            'types' => [self::TYPE],
            'position' => 'main',
            'fields' => [
                $field('start', 'datetime', 'Starts', 'تبدأ', ['required' => '1', 'indexed' => '1', 'translatable' => '0', 'help' => ['en' => 'In the site\'s time zone.', 'ar' => 'بتوقيت الموقع.']]),
                $field('end', 'datetime', 'Ends', 'تنتهي', ['required' => '1', 'indexed' => '1', 'translatable' => '0', 'help' => ['en' => 'Not before the start. For an all-day event, any time on its last day.', 'ar' => 'لا يسبق البداية. للفعالية التي تستغرق اليوم كله، أي وقت في يومها الأخير.']]),
                $field('all_day', 'boolean', 'All day', 'طوال اليوم', ['translatable' => '0', 'help' => ['en' => 'Show the dates without times.', 'ar' => 'إظهار التواريخ دون الأوقات.']]),
                $field('venue', 'text', 'Venue', 'المكان', ['config' => ['max_length' => 191]]),
                $field('address', 'textarea', 'Address', 'العنوان', ['config' => ['max_length' => 500]]),
                $field('online', 'link', 'Online link', 'رابط المشاركة عن بُعد', ['help' => ['en' => 'For an online or hybrid event.', 'ar' => 'للفعالية عبر الإنترنت أو المختلطة.']]),
                $field('registration', 'link', 'Registration link', 'رابط التسجيل', ['help' => ['en' => 'Or place a form from the forms module in the event\'s content.', 'ar' => 'أو ضع نموذجًا من وحدة النماذج في محتوى الفعالية.']]),
                $field('cost', 'text', 'Cost', 'الرسوم', ['config' => ['max_length' => 191], 'help' => ['en' => 'For example "Free" or "50 EGP".', 'ar' => 'مثل «مجانًا» أو «50 جنيهًا».']]),
            ],
        ];
    }
}
