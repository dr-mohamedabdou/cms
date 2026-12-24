<?php

declare(strict_types=1);

namespace CmsGovernment\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The government/service_finder block (ADR-042): services by title, with a
 * form sent by GET (text or service code, category, audience and channel),
 * so it needs no script; paged.
 */
final class ServiceFinderBlock implements BlockTypeInterface
{
    public const string NAME = 'government/service_finder';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'government.block.service_finder';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('category', 'text', ['en' => 'Category', 'ar' => 'التصنيف'], ['en' => 'The category\'s slug, such as "licences": only its services and those of its subcategories. Leave empty for all.', 'ar' => 'الاسم اللطيف للتصنيف، مثل «التراخيص»: خدماته وخدمات تصنيفاته الفرعية فقط. اتركه فارغًا لعرض الكل.'], ['max_length' => 191], false),
            new FieldDefinition('count', 'number', ['en' => 'Services per page', 'ar' => 'عدد الخدمات في الصفحة'], ['en' => '5 to 50.', 'ar' => 'من 5 إلى 50.'], ['integer' => true, 'min' => 5, 'max' => 50], false),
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
        return '@government/blocks/service_finder.html.twig';
    }
}
