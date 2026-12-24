<?php

declare(strict_types=1);

namespace CmsGovernment;

/**
 * The module's content model (ADR-042): the service type with its
 * categories, audiences and details, and the tender type with its dates
 * and documents. Defined again on upgrade, so a change here reaches
 * installed sites.
 */
final class Schema
{
    public const string SERVICE = 'gov_service';
    public const string CATEGORY = 'service_category';
    public const string AUDIENCE = 'service_audience';
    public const string SERVICE_GROUP = 'gov_service_details';

    public const string TENDER = 'tender';
    public const string TENDER_GROUP = 'tender_details';

    /** Where a service can be applied for, in the order shown. */
    public const array CHANNELS = [
        'online' => ['Online', 'عبر الإنترنت', 'https://schema.org/OnlineService'],
        'centre' => ['At a service centre', 'في مركز الخدمة', null],
        'phone' => ['By telephone', 'عبر الهاتف', null],
        'post' => ['By post', 'بالبريد', null],
    ];

    /** Units of the processing time. */
    public const array UNITS = [
        'immediate' => ['Immediately', 'فورًا'],
        'hours' => ['Hours', 'ساعات'],
        'working_days' => ['Working days', 'أيام عمل'],
    ];

    /** Open tenders: closing now or later. */
    public const array OPEN = ['closes' => ['gte' => 'now']];

    /** Closed tenders: closed before now. */
    public const array CLOSED = ['closes' => ['lt' => 'now']];

    private function __construct() {}

    /**
     * The service type. Its key differs from the old starter pack's
     * "service" type, and so does its address, so that a site that applied
     * that pack can activate the module and keep both.
     *
     * @return array<string, mixed>
     */
    public static function service(): array
    {
        return [
            'key' => self::SERVICE,
            'name' => ['en' => 'Government service', 'ar' => 'خدمة حكومية'],
            'name_plural' => ['en' => 'Government services', 'ar' => 'الخدمات الحكومية'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'service', 'ar' => 'خدمة'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'all', 'label' => ['en' => 'All services', 'ar' => 'كل الخدمات'], 'where' => [], 'sort' => 'title'],
                ['key' => 'online', 'label' => ['en' => 'Online services', 'ar' => 'الخدمات الإلكترونية'], 'where' => ['channels' => 'online'], 'sort' => 'title'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function categories(): array
    {
        return [
            'key' => self::CATEGORY,
            'name' => ['en' => 'Service categories', 'ar' => 'تصنيفات الخدمات'],
            'hierarchical' => '1',
            'types' => [self::SERVICE],
            'url_base' => ['en' => 'service-category', 'ar' => 'تصنيف-الخدمات'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function audiences(): array
    {
        return [
            'key' => self::AUDIENCE,
            'name' => ['en' => 'Service audiences', 'ar' => 'الفئات المستفيدة'],
            'hierarchical' => '0',
            'types' => [self::SERVICE],
            'url_base' => ['en' => 'service-audience', 'ar' => 'الفئة-المستفيدة'],
        ];
    }

    /**
     * The service's code and channels are indexed: the finder looks a
     * service up by its code and filters by channel.
     *
     * @return array<string, mixed>
     */
    public static function serviceFields(): array
    {
        $field = self::field(...);
        $channels = [];
        foreach (self::CHANNELS as $value => [$en, $ar]) {
            $channels[] = ['value' => $value, 'label' => ['en' => $en, 'ar' => $ar]];
        }
        $units = [];
        foreach (self::UNITS as $value => [$en, $ar]) {
            $units[] = ['value' => $value, 'label' => ['en' => $en, 'ar' => $ar]];
        }

        return [
            'key' => self::SERVICE_GROUP,
            'name' => ['en' => 'Service details', 'ar' => 'تفاصيل الخدمة'],
            'types' => [self::SERVICE],
            'position' => 'main',
            'fields' => [
                $field('code', 'text', 'Service code', 'رمز الخدمة', ['indexed' => '1', 'translatable' => '0', 'config' => ['max_length' => 32], 'help' => ['en' => 'For example "CIV-001". Visitors can find the service by it.', 'ar' => 'مثل «CIV-001». يستطيع الزوار العثور على الخدمة به.']]),
                $field('steps', 'repeater', 'Steps', 'الخطوات', ['config' => ['max' => 30, 'fields' => [
                    $field('title', 'text', 'Step', 'الخطوة', ['required' => '1', 'config' => ['max_length' => 191]]),
                    $field('description', 'textarea', 'Description', 'الوصف', ['config' => ['max_length' => 1000]]),
                ]]]),
                $field('documents', 'repeater', 'Required documents', 'المستندات المطلوبة', ['config' => ['max' => 30, 'fields' => [
                    $field('name', 'text', 'Document', 'المستند', ['required' => '1', 'config' => ['max_length' => 191]]),
                    $field('note', 'text', 'Note', 'ملاحظة', ['config' => ['max_length' => 255]]),
                    $field('optional', 'boolean', 'Only in some cases', 'في بعض الحالات فقط'),
                    $field('link', 'link', 'Link (a form to download, for example)', 'رابط (نموذج للتنزيل مثلًا)'),
                ]]]),
                $field('fees', 'repeater', 'Fees', 'الرسوم', ['help' => ['en' => 'Leave empty when the service is free. The currency is set in the module\'s settings.', 'ar' => 'اتركها فارغة إذا كانت الخدمة مجانية. تُضبط العملة في إعدادات الوحدة.'], 'config' => ['max' => 20, 'fields' => [
                    $field('label', 'text', 'Fee', 'الرسم', ['required' => '1', 'config' => ['max_length' => 191]]),
                    $field('amount', 'number', 'Amount', 'المبلغ', ['required' => '1', 'config' => ['min' => 0, 'max' => 1000000000]]),
                    $field('note', 'text', 'Note', 'ملاحظة', ['config' => ['max_length' => 255]]),
                ]]]),
                $field('duration', 'number', 'Processing time', 'مدة الإنجاز', ['translatable' => '0', 'config' => ['integer' => true, 'min' => 1, 'max' => 365]]),
                $field('duration_unit', 'select', 'Processing time unit', 'وحدة مدة الإنجاز', ['translatable' => '0', 'config' => ['options' => $units], 'help' => ['en' => 'With "Immediately" the number is not needed.', 'ar' => 'مع «فورًا» لا حاجة إلى العدد.']]),
                $field('channels', 'multi_select', 'Where to apply', 'قنوات التقديم', ['indexed' => '1', 'translatable' => '0', 'config' => ['options' => $channels]]),
                $field('apply_url', 'text', 'Online application address', 'عنوان التقديم الإلكتروني', ['translatable' => '0', 'config' => ['max_length' => 1000], 'help' => ['en' => 'An address that starts with https://. Visitors see an "Apply online" button.', 'ar' => 'عنوان يبدأ بـ https://. يرى الزوار زر «قدّم إلكترونيًا».']]),
                $field('phone', 'text', 'Telephone', 'الهاتف', ['translatable' => '0', 'config' => ['max_length' => 40]]),
                $field('email', 'text', 'E-mail', 'البريد الإلكتروني', ['translatable' => '0', 'config' => ['max_length' => 191]]),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function tender(): array
    {
        return [
            'key' => self::TENDER,
            'name' => ['en' => 'Tender', 'ar' => 'مناقصة'],
            'name_plural' => ['en' => 'Tenders', 'ar' => 'المناقصات'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'tenders', 'ar' => 'المناقصات'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'open', 'label' => ['en' => 'Open', 'ar' => 'المفتوحة'], 'where' => self::OPEN, 'sort' => 'closes'],
                ['key' => 'closed', 'label' => ['en' => 'Closed', 'ar' => 'المغلقة'], 'where' => self::CLOSED, 'sort' => '-closes'],
            ],
        ];
    }

    /**
     * The closing date is indexed: open tenders are those closing now or
     * later. A tender is awarded once its award note is written.
     *
     * @return array<string, mixed>
     */
    public static function tenderFields(): array
    {
        $field = self::field(...);

        return [
            'key' => self::TENDER_GROUP,
            'name' => ['en' => 'Tender details', 'ar' => 'تفاصيل المناقصة'],
            'types' => [self::TENDER],
            'position' => 'main',
            'fields' => [
                $field('reference', 'text', 'Tender number', 'رقم المناقصة', ['indexed' => '1', 'translatable' => '0', 'config' => ['max_length' => 64]]),
                $field('issued', 'date', 'Issue date', 'تاريخ الطرح', ['translatable' => '0']),
                $field('closes', 'datetime', 'Bids close', 'آخر موعد لتقديم العطاءات', ['indexed' => '1', 'translatable' => '0', 'required' => '1', 'help' => ['en' => 'In the site\'s time zone. The tender is shown as closed from then on.', 'ar' => 'بتوقيت الموقع. تظهر المناقصة مغلقة بعده.']]),
                $field('opening', 'datetime', 'Bids are opened', 'موعد فتح المظاريف', ['translatable' => '0']),
                $field('fee', 'number', 'Price of the tender documents', 'ثمن كراسة الشروط', ['translatable' => '0', 'config' => ['min' => 0, 'max' => 1000000000], 'help' => ['en' => 'Leave empty when the documents are free.', 'ar' => 'اتركه فارغًا إذا كانت الكراسة مجانية.']]),
                $field('files', 'repeater', 'Tender documents', 'وثائق المناقصة', ['config' => ['max' => 20, 'fields' => [
                    $field('label', 'text', 'Name', 'الاسم', ['config' => ['max_length' => 191]]),
                    $field('file', 'media', 'File', 'الملف', ['required' => '1', 'config' => ['kinds' => ['document']]]),
                ]]]),
                $field('award', 'textarea', 'Award', 'الترسية', ['config' => ['max_length' => 2000], 'help' => ['en' => 'Who the tender was awarded to, once it is. The tender is then shown as awarded.', 'ar' => 'الجهة التي رست عليها المناقصة عند ترسيتها. تظهر المناقصة حينها مُرساة.']]),
            ],
        ];
    }

    /**
     * @param array<string, mixed> $extra
     *
     * @return array<string, mixed>
     */
    private static function field(string $key, string $type, string $en, string $ar, array $extra = []): array
    {
        return ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;
    }
}
