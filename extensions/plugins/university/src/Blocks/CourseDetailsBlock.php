<?php

declare(strict_types=1);

namespace CmsUniversity\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The university/course_details block (ADR-043): a course's code, credit and
 * contact hours and its prerequisites. When a course's body has none, the
 * module puts one first.
 */
final class CourseDetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'university/course_details';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'university.block.course_details';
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
        return '@university/blocks/course_details.html.twig';
    }
}
