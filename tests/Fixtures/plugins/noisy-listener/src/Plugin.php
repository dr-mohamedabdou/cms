<?php

declare(strict_types=1);

namespace Fixture\NoisyListener;

use Cms\Extension\Api\Event\Events;
use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\Event\PluginEvent;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Throws from its listener, filter and hook: the core action must go on.
 * Also tries to reach a capability it was not granted.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->listen(Events::CONTENT_SAVED, [self::class, 'saved']);
        $plugin->filter(Filters::SITEMAP_ENTRIES, [self::class, 'sitemap']);
        $plugin->hook(Filters::HOOK_HEAD, [self::class, 'head']);
    }

    public function boot(PluginContext $context): void {}

    public function saved(PluginEvent $event, PluginContext $context): void
    {
        throw new \RuntimeException('Listener exploded.');
    }

    /**
     * @param list<array<string, mixed>> $entries
     *
     * @return list<array<string, mixed>>
     */
    public function sitemap(array $entries, PluginContext $context, string $language): array
    {
        $context->mailer(); // not granted: throws CapabilityNotGrantedException

        return $entries;
    }

    /**
     * @param array<string, mixed> $vars
     */
    public function head(array $vars, PluginContext $context): string
    {
        throw new \LogicException('Hook exploded.');
    }
}
