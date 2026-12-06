<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A paragraph of rich text.
 */
final class ParagraphBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'paragraph';
    }

    public function attributes(): array
    {
        return [self::field('text', 'rich_text', true, ['rows' => 4])];
    }
}
