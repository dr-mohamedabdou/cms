<?php

declare(strict_types=1);

namespace CmsDocuments;

/**
 * The module's content model (ADR-040): the document type, its category
 * tree and its details. Defined again on upgrade, so a change here reaches
 * installed sites.
 */
final class Schema
{
    public const string TYPE = 'document';

    public const string TAXONOMY = 'document_category';

    public const string GROUP = 'document_details';

    /** Statuses besides "in force", which is no status at all. */
    public const string SUPERSEDED = 'superseded';
    public const string WITHDRAWN = 'withdrawn';

    private function __construct() {}

    /**
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        return [
            'key' => self::TYPE,
            'name' => ['en' => 'Document', 'ar' => 'وثيقة'],
            'name_plural' => ['en' => 'Documents', 'ar' => 'الوثائق'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'documents', 'ar' => 'wathaiq'],
            'supports' => ['title', 'excerpt', 'blocks', 'revisions', 'taxonomies'],
            'workflow' => 'editorial',
            'archive_views' => [
                ['key' => 'current', 'label' => ['en' => 'In force', 'ar' => 'السارية'], 'where' => ['status' => null], 'sort' => '-issued'],
                ['key' => 'all', 'label' => ['en' => 'All documents', 'ar' => 'كل الوثائق'], 'where' => [], 'sort' => '-issued'],
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function categories(): array
    {
        return [
            'key' => self::TAXONOMY,
            'name' => ['en' => 'Document categories', 'ar' => 'تصنيفات الوثائق'],
            'hierarchical' => '1',
            'types' => [self::TYPE],
            'url_base' => ['en' => 'document-category', 'ar' => 'tasnif-wathaiq'],
        ];
    }

    /**
     * The reference, issue date, status and replacement are indexed: the
     * library finds and filters by them, and a document lists those it
     * replaced. An empty status means the document is in force.
     *
     * @return array<string, mixed>
     */
    public static function fields(): array
    {
        $field = static fn(string $key, string $type, string $en, string $ar, array $extra = []): array => ['key' => $key, 'type' => $type, 'label' => ['en' => $en, 'ar' => $ar]] + $extra;

        return [
            'key' => self::GROUP,
            'name' => ['en' => 'Document details', 'ar' => 'تفاصيل الوثيقة'],
            'types' => [self::TYPE],
            'position' => 'main',
            'fields' => [
                $field('file', 'media', 'File', 'الملف', ['translatable' => '1', 'config' => ['kinds' => ['document']], 'help' => ['en' => 'A PDF, Word, Excel, PowerPoint, OpenDocument, text or CSV file from the media library. Anyone with the file\'s address can download it.', 'ar' => 'ملف PDF أو Word أو Excel أو PowerPoint أو OpenDocument أو نص أو CSV من مكتبة الوسائط. يستطيع تنزيله كل من لديه عنوانه.']]),
                $field('reference', 'text', 'Reference number', 'الرقم المرجعي', ['indexed' => '1', 'translatable' => '0', 'config' => ['max_length' => 64], 'help' => ['en' => 'For example "HR-POL-012". Visitors can find the document by it.', 'ar' => 'مثل «HR-POL-012». يستطيع الزوار العثور على الوثيقة به.']]),
                $field('issued', 'date', 'Issue date', 'تاريخ الإصدار', ['indexed' => '1', 'translatable' => '0']),
                $field('version', 'text', 'Version', 'الإصدار', ['translatable' => '0', 'config' => ['max_length' => 40]]),
                $field('status', 'select', 'Status', 'الحالة', ['indexed' => '1', 'translatable' => '0', 'config' => ['options' => [
                    ['value' => self::SUPERSEDED, 'label' => ['en' => 'Superseded', 'ar' => 'مُستبدلة']],
                    ['value' => self::WITHDRAWN, 'label' => ['en' => 'Withdrawn', 'ar' => 'ملغاة']],
                ]], 'help' => ['en' => 'Leave empty while the document is in force.', 'ar' => 'اتركها فارغة ما دامت الوثيقة سارية.']]),
                $field('replaced_by', 'relation', 'Replaced by', 'حلّت محلها', ['indexed' => '1', 'config' => ['types' => [self::TYPE], 'max' => 1], 'help' => ['en' => 'The document that replaces this one. Set the status to Superseded too.', 'ar' => 'الوثيقة التي تحل محل هذه. اجعل الحالة «مُستبدلة» أيضًا.']]),
                $field('owner', 'text', 'Responsible office', 'الجهة المسؤولة', ['config' => ['max_length' => 191]]),
            ],
        ];
    }
}
