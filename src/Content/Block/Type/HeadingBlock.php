<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A section heading, levels 2 to 6 (the page title is the only level 1).
 */
final class HeadingBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'heading';
    }

    public function attributes(): array
    {
        return [
            self::field('level', 'select', true, self::options(['2', '3', '4', '5', '6'])),
            self::field('text', 'text', true, ['max_length' => 255]),
        ];
    }
}
