<?php

declare(strict_types=1);

namespace CmsJobs\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The jobs/details block: a vacancy's terms, closing date and how to apply.
 * On a vacancy's page it shows that vacancy, wherever the editor placed
 * it; when the body has none, the module puts one first.
 */
final class DetailsBlock implements BlockTypeInterface
{
    public const string NAME = 'jobs/details';

    public function name(): string
    {
        return 'jobs/details';
    }

    public function label(): string
    {
        return 'jobs.block.details';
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
        return '@jobs/blocks/details.html.twig';
    }
}
