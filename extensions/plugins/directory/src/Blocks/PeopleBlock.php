<?php

declare(strict_types=1);

namespace CmsDirectory\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The directory/people block (ADR-039): people in sort-name order, with a
 * search form (name, department) and a letter index that work as plain GET
 * links, so they need no script; paged.
 */
final class PeopleBlock implements BlockTypeInterface
{
    public const string NAME = 'directory/people';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'directory.block.people';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('unit', 'relation', ['en' => 'Department', 'ar' => 'الإدارة'], ['en' => 'Only people in this department and its sub-units. Leave empty for everyone.', 'ar' => 'الموظفون في هذه الإدارة وما يتبعها فقط. اتركه فارغًا لعرض الجميع.'], ['types' => ['unit'], 'max' => 1], false),
            new FieldDefinition('count', 'number', ['en' => 'People per page', 'ar' => 'عدد الموظفين في الصفحة'], ['en' => '5 to 50.', 'ar' => 'من 5 إلى 50.'], ['integer' => true, 'min' => 5, 'max' => 50], true),
            new FieldDefinition('hide_search', 'boolean', ['en' => 'Hide the search form and letters', 'ar' => 'إخفاء نموذج البحث والحروف'], [], [], false),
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
        return '@directory/blocks/people.html.twig';
    }
}
