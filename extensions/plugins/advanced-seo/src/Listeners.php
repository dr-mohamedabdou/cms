<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\Event\PluginEvent;
use Cms\Extension\Api\PluginContext;

/**
 * Content events (ADR-041): the changed item, and the pages that link to
 * it when it appears, disappears or moves, are checked again.
 */
final class Listeners
{
    public function changed(PluginEvent $event, PluginContext $context): void
    {
        $uuid = $event->string('uuid');
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/Di', $uuid) === 1) {
            (new Auditor($context))->refresh($uuid);
        }
    }
}
