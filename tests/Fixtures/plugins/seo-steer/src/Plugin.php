<?php

declare(strict_types=1);

namespace Fixture\SeoSteer;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Steers an item page's canonical address and robots meta through the
 * seo.head filter (ADR-041), by the item's address.
 */
final class Plugin implements PluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->filter(Filters::SEO_HEAD, [self::class, 'head']);
    }

    public function boot(PluginContext $context): void {}

    /**
     * @param array{canonical: string, robots: array{noindex: bool, nofollow: bool}} $head
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return array<string, mixed>
     */
    public function head(array $head, PluginContext $context, array $item): array
    {
        $slug = basename($item['url']);

        return match ($slug) {
            'syndicated' => ['canonical' => 'https://origin.example/story?id=7', 'robots' => $head['robots']],
            'unsafe' => ['canonical' => 'javascript:alert(1)', 'robots' => $head['robots']],
            'relative' => ['canonical' => '/elsewhere', 'robots' => $head['robots']],
            'hidden' => ['canonical' => $head['canonical'], 'robots' => ['noindex' => true, 'nofollow' => true]],
            'lifted' => ['canonical' => $head['canonical'], 'robots' => ['noindex' => false, 'nofollow' => false]],
            default => $head,
        };
    }
}
