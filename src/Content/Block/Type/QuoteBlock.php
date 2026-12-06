<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A quotation with an optional citation.
 */
final class QuoteBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'quote';
    }

    public function attributes(): array
    {
        return [
            self::field('text', 'rich_text', true, ['rows' => 4]),
            self::field('citation', 'text', false, ['max_length' => 255]),
        ];
    }
}
