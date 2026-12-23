<?php

declare(strict_types=1);

namespace Fixture\ItemAware;

use Cms\Extension\Api\Event\Filters;
use Cms\Extension\Api\InstallablePluginInterface;
use Cms\Extension\Api\PluginContext;
use Cms\Extension\Api\PluginInterface;
use Cms\Extension\Api\PluginRegistrar;

/**
 * Defines a type with a field group, and uses the item passed to the
 * content.render.blocks and seo.structured_data filters (ADR-038).
 */
final class Plugin implements PluginInterface, InstallablePluginInterface
{
    public function register(PluginRegistrar $plugin): void
    {
        $plugin->filter(Filters::CONTENT_RENDER_BLOCKS, [self::class, 'blocks']);
        $plugin->filter(Filters::SEO_STRUCTURED_DATA, [self::class, 'structuredData']);
    }

    public function boot(PluginContext $context): void {}

    public function install(PluginContext $context): void
    {
        $context->contentModel()->defineType([
            'key' => 'gig',
            'name' => ['en' => 'Gig'],
            'name_plural' => ['en' => 'Gigs'],
            'routable' => '1',
            'has_archive' => '1',
            'url_base' => ['en' => 'gigs'],
            'workflow' => 'editorial',
            'supports' => ['title', 'excerpt', 'blocks', 'revisions'],
        ]);
        $context->contentModel()->defineFieldGroup([
            'key' => 'gig_details',
            'name' => ['en' => 'Gig details'],
            'types' => ['gig'],
            'fields' => [['key' => 'when', 'type' => 'datetime', 'label' => ['en' => 'When'], 'indexed' => '1']],
        ]);
    }

    public function upgrade(PluginContext $context, string $from): void {}

    public function uninstall(PluginContext $context, bool $keepData): void
    {
        $context->contentModel()->removeUnused();
    }

    /**
     * @param array<mixed> $blocks
     * @param array{uuid: string, type: string, language: string}|null $item
     *
     * @return array<mixed>
     */
    public function blocks(array $blocks, PluginContext $context, string $language, ?array $item): array
    {
        if ($item === null || $item['type'] !== 'gig') {
            return $blocks;
        }
        array_unshift($blocks, ['type' => 'paragraph', 'v' => 1, 'attrs' => ['text' => 'Gig ' . $item['uuid'] . ' in ' . $language], 'children' => []]);

        return $blocks;
    }

    /**
     * @param list<array<string, mixed>> $nodes
     * @param array{uuid: string, type: string, language: string, url: string} $item
     *
     * @return list<mixed> one value is not a node, to show that the core drops it
     */
    public function structuredData(array $nodes, PluginContext $context, array $item): array
    {
        if ($item['type'] === 'gig') {
            $nodes[] = ['@type' => 'Event', 'name' => '</script><b>', 'url' => $item['url']];
            $nodes[] = 'not a node';
        }

        return $nodes;
    }
}
