<?php

declare(strict_types=1);

namespace CmsUniversity\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\FieldDefinition;

/**
 * The university/deadlines block (ADR-043): programmes whose application
 * deadline has not passed, the soonest first.
 */
final class DeadlinesBlock implements BlockTypeInterface
{
    public const string NAME = 'university/deadlines';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'university.block.deadlines';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [
            new FieldDefinition('level', 'text', ['en' => 'Level', 'ar' => 'المستوى'], ['en' => 'The level\'s slug, such as "master". Leave empty for all levels.', 'ar' => 'الاسم اللطيف للمستوى، مثل «ماجستير». اتركه فارغًا لكل المستويات.'], ['max_length' => 191], false),
            new FieldDefinition('count', 'number', ['en' => 'Programmes shown', 'ar' => 'عدد البرامج المعروضة'], ['en' => '1 to 50.', 'ar' => 'من 1 إلى 50.'], ['integer' => true, 'min' => 1, 'max' => 50], false),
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
        return '@university/blocks/deadlines.html.twig';
    }
}
