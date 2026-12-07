<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentPurged;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Contracts\Content\BlockTypeProviderInterface;
use Cms\Contracts\Content\FieldTypeProviderInterface;
use Cms\Events\EventListenerProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\View\TwigExtensionProviderInterface;

/**
 * The media library (Phase 7, ADR-026).
 */
final class MediaServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, FieldTypeProviderInterface, BlockTypeProviderInterface, TwigExtensionProviderInterface, EventListenerProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return MediaPermissions::definitions();
    }

    public function fieldTypes(): array
    {
        return [Field\MediaField::class, Field\GalleryField::class];
    }

    public function blockTypes(): array
    {
        return [Block\ImageBlock::class, Block\GalleryBlock::class, Block\FileBlock::class];
    }

    public function twigExtensions(): array
    {
        return [MediaTwigExtension::class];
    }

    public function listeners(): array
    {
        return [
            ContentIndexed::class => [[MediaUsageTracker::class, 'onIndexed']],
            ContentPurged::class => [[MediaUsageTracker::class, 'onPurged']],
        ];
    }
}
