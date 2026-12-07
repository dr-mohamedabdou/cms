<?php

declare(strict_types=1);

namespace Cms\Media\Block;

use Cms\Content\Block\Type\AbstractBlockType;

/**
 * A grid of 2 to 50 images.
 */
final class GalleryBlock extends AbstractBlockType
{
    public const int MIN_IMAGES = 2;

    public function name(): string
    {
        return 'gallery';
    }

    public function attributes(): array
    {
        return [
            self::field('images', 'gallery', true, ['max' => 50]),
            self::field('columns', 'select', true, self::options(['3', '2', '4'])),
        ];
    }

    public function validate(array $attrs): array
    {
        $images = $attrs['images'] ?? [];

        return is_array($images) && count($images) < self::MIN_IMAGES ? ['images' => 'validation.media.gallery_min'] : [];
    }
}
