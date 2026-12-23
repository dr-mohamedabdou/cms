<?php

declare(strict_types=1);

namespace CmsDirectory\Blocks;

use Cms\Contracts\Content\BlockTypeInterface;

/**
 * The directory/unit block: a department's head, contact details, sub-units
 * and people. On a department's page it shows that department; when the
 * body has none, the module puts one first.
 */
final class UnitBlock implements BlockTypeInterface
{
    public const string NAME = 'directory/unit';

    public function name(): string
    {
        return self::NAME;
    }

    public function label(): string
    {
        return 'directory.block.unit';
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
        return '@directory/blocks/unit.html.twig';
    }
}
