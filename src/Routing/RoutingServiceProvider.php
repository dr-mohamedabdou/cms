<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Item\ContentIndexed;
use Cms\Content\Item\ContentPurged;
use Cms\Content\Type\ContentTypeSaved;
use Cms\Events\EventListenerProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Settings\SettingsProviderInterface;

/**
 * Language-aware public URLs (Phase 8, ADR-027).
 */
final class RoutingServiceProvider implements ServiceProviderInterface, SettingsProviderInterface, EventListenerProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function settings(): array
    {
        return RoutingSettings::definitions();
    }

    public function listeners(): array
    {
        return [
            ContentIndexed::class => [[UrlPathIndexer::class, 'onIndexed']],
            ContentPurged::class => [[UrlPathIndexer::class, 'onPurged']],
            ContentTypeSaved::class => [[UrlPathIndexer::class, 'onTypeSaved']],
        ];
    }
}
