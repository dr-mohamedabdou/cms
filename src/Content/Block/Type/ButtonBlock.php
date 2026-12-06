<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * A call-to-action link styled as a button.
 */
final class ButtonBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'button';
    }

    public function attributes(): array
    {
        return [
            self::field('text', 'text', true, ['max_length' => 120]),
            self::field('url', 'link', true),
            self::field('style', 'select', true, self::options(['primary', 'secondary'])),
        ];
    }
}
