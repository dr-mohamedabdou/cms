<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * One column of a columns block.
 */
final class ColumnBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'column';
    }

    public function children(): array
    {
        return self::CONTENT_BLOCKS;
    }

    public function childLimits(): array
    {
        return [0, 50];
    }

    public function parents(): array
    {
        return ['columns'];
    }
}
