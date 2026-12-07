<?php

declare(strict_types=1);

namespace Cms\Media\Block;

use Cms\Content\Block\Type\AbstractBlockType;

/**
 * A download link to a file from the library, with its type and size.
 */
final class FileBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'file';
    }

    public function attributes(): array
    {
        return [
            self::field('file', 'media', true),
            self::field('text', 'text', false, ['max_length' => 120]),
        ];
    }
}
