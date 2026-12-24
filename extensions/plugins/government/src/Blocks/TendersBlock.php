<?php

declare(strict_types=1);

namespace CmsGovernment\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The government/tenders block (ADR-042): open tenders, closing soonest
 * first, or closed ones, the latest first; paged.
 */
final class TendersBlock implements BlockTypeInterface
{
    public const string NAME = 'government/tenders';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'government.block.tenders';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('show', 'select', ['en' => 'Tenders', 'ar' => 'المناقصات'], [], ['options' => [
                ['value' => 'open', 'label' => ['en' => 'Open, closing soonest first', 'ar' => 'المفتوحة، الأقرب إغلاقًا أولًا']],
                ['value' => 'closed', 'label' => ['en' => 'Closed, latest first', 'ar' => 'المغلقة، الأحدث أولًا']],
            ]], false),
            new FieldDefinition('count', 'number', ['en' => 'Tenders per page', 'ar' => 'عدد المناقصات في الصفحة'], ['en' => '5 to 50.', 'ar' => 'من 5 إلى 50.'], ['integer' => true, 'min' => 5, 'max' => 50], false),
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
        return '@government/blocks/tenders.html.twig';
    }
}
