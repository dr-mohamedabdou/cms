<?php

declare(strict_types=1);

namespace Cms\Content\Block\Type;

/**
 * Shows the published blocks of a reusable block item.
 */
final class ReusableBlockReference extends AbstractBlockType
{
    public function name(): string
    {
        return 'reusable_block';
    }

    public function attributes(): array
    {
        return [self::field('ref', 'relation', true, ['types' => ['reusable_block'], 'max' => 1])];
    }
}
