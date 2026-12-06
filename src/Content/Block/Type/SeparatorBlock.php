<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A thematic break.
 */
final class SeparatorBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'separator';
    }
}
