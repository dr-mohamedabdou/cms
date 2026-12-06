<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A bulleted or numbered list; each line of `items` is one item.
 */
final class ListBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'list';
    }

    public function attributes(): array
    {
        return [
            self::field('ordered', 'boolean'),
            self::field('items', 'rich_text', true, ['rows' => 6]),
        ];
    }
}
