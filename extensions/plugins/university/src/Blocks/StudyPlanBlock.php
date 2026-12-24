<?php

declare(strict_types=1);

namespace CmsUniversity\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The university/study_plan block (ADR-043): a programme's study plan, one
 * table for each year or semester with its courses and credit total. When
 * a programme's body has none, the module puts one last.
 */
final class StudyPlanBlock implements BlockTypeInterface
{
    public const string NAME = 'university/study_plan';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'university.block.study_plan';
    }

    public function version(): int
    {
        return 1;
    }

    public function attributes(): array
    {
        return [];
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
        return '@university/blocks/study_plan.html.twig';
    }
}
