<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * Two to four columns side by side, stacked on narrow screens.
 */
final class ColumnsBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'columns';
    }

    public function children(): array
    {
        return ['column'];
    }

    public function childLimits(): array
    {
        return [2, 4];
    }
}
