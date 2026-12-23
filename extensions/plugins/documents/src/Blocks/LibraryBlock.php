<?php

declare(strict_types=1);

namespace CmsDocuments\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The documents/library block (ADR-040): documents newest issued first,
 * with a search form (text or reference, category, year, and status when
 * older documents are included) sent by GET, so it needs no script; paged.
 */
final class LibraryBlock implements BlockTypeInterface
{
    public const string NAME = 'documents/library';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'documents.block.library';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('category', 'text', ['en' => 'Category', 'ar' => 'التصنيف'], ['en' => 'The category\'s slug, such as "policies": only its documents and those of its subcategories. Leave empty for all.', 'ar' => 'الاسم اللطيف للتصنيف، مثل «السياسات»: وثائقه ووثائق تصنيفاته الفرعية فقط. اتركه فارغًا لعرض الكل.'], ['max_length' => 191], false),
            new FieldDefinition('include_old', 'boolean', ['en' => 'Include superseded and withdrawn documents', 'ar' => 'تضمين الوثائق المستبدلة والملغاة'], ['en' => 'Visitors can then choose a status.', 'ar' => 'يستطيع الزوار حينها اختيار الحالة.'], [], false),
            new FieldDefinition('count', 'number', ['en' => 'Documents per page', 'ar' => 'عدد الوثائق في الصفحة'], ['en' => '5 to 50.', 'ar' => 'من 5 إلى 50.'], ['integer' => true, 'min' => 5, 'max' => 50], true),
            new FieldDefinition('hide_search', 'boolean', ['en' => 'Hide the search form', 'ar' => 'إخفاء نموذج البحث'], [], [], false),
        ];
    }

    public function children(): ?array
    {
        return null;
    }

    public function childLimits(): array
    {
        return [0, 1];
    }

    public function parents(): ?array
    {
        return null;
    }

    public function validate(array $attrs): array
    {
        return [];
    }

    public function template(): string
    {
        return '@documents/blocks/library.html.twig';
    }
}
