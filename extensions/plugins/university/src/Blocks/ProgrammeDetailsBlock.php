<?php

declare(strict_types=1);

namespace CmsUniversity\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The university/programme_details block (ADR-043): a programme's key facts,
 * entry requirements, career outcomes, tuition and how to apply. On a
 * programme's page it shows that programme; when the body has none, the
 * module puts one first.
 */
final class ProgrammeDetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'university/programme_details';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'university.block.programme_details';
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
        return '@university/blocks/programme_details.html.twig';
    }
}
