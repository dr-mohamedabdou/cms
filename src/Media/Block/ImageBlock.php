<?php

declare(strict_types=1);

namespace Cms\Media\Block;

use Cms\Content\Block\Type\AbstractBlockType;
use Cms\Media\Upload\FileType;

/**
 * One image from the library, with an optional caption (otherwise the
 * image's own caption), link and display size.
 */
final class ImageBlock extends AbstractBlockType
{
    public function name(): string
    {
        return 'image';
    }

    public function attributes(): array
    {
        return [
            self::field('image', 'media', true, ['kinds' => [FileType::IMAGE]]),
            self::field('caption', 'text', false, ['max_length' => 300]),
            self::field('link', 'link', false),
            self::field('size', 'select', true, self::options(['large', 'medium', 'full'])),
        ];
    }
}
