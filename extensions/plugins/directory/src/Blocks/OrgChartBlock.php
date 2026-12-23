<?php

declare(strict_types=1);

namespace CmsDirectory\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The directory/org_chart block (ADR-039): departments as nested lists of
 * links, each with its head, styled as a chart by the module's stylesheet
 * and readable as an outline without it.
 */
final class OrgChartBlock implements BlockTypeInterface
{
    public const string NAME = 'directory/org_chart';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'directory.block.org_chart';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('root', 'relation', ['en' => 'Start from', 'ar' => 'البدء من'], ['en' => 'A department to chart; leave empty for the whole organization.', 'ar' => 'إدارة يبدأ منها الهيكل؛ اتركه فارغًا لعرض المؤسسة كلها.'], ['types' => ['unit'], 'max' => 1], false),
            new FieldDefinition('depth', 'number', ['en' => 'Levels', 'ar' => 'عدد المستويات'], ['en' => '1 to 6.', 'ar' => 'من 1 إلى 6.'], ['integer' => true, 'min' => 1, 'max' => 6], true),
            new FieldDefinition('show_heads', 'boolean', ['en' => 'Show each department\'s head', 'ar' => 'عرض رئيس كل إدارة'], [], [], false),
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
        return '@directory/blocks/org-chart.html.twig';
    }
}
