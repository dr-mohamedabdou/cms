<?php

declare(strict_types=1);

namespace Cms\Menus;

use Cms\Content\Block\BlockRenderer;
use Cms\Content\Block\BlockTypeRegistry;
use Cms\Content\Block\ReusableBlockSource;
use Cms\Theme\RenderContext;
use Psr\Log\LoggerInterface;
use Twig\Environment;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Theme functions for menus and regions (THEME_DEVELOPMENT.md §5):
 * `menu(location)` gives the entries for a location, rendered with the core
 * `@core/menu.html.twig` partial or the theme's own markup;
 * `region(name)` renders a region's blocks; `region_has_blocks(name)`
 * lets a layout leave out an empty sidebar.
 *
 * @internal
 */
final class MenuTwigExtension extends AbstractExtension
{
    /** @var array<string, list<array<string, mixed>>> */
    private array $regions = [];

    public function __construct(
        private readonly MenuTree $tree,
        private readonly RegionService $regionService,
        private readonly RenderContext $context,
        private readonly BlockTypeRegistry $blockTypes,
        private readonly ReusableBlockSource $reusable,
        private readonly LoggerInterface $logger,
    ) {}

    public function getFunctions(): array
    {
        return [
            new TwigFunction('menu', $this->tree->forLocation(...)),
            new TwigFunction('region', $this->region(...), ['needs_environment' => true, 'is_safe' => ['html']]),
            new TwigFunction('region_has_blocks', fn(string $name): bool => $this->blocks($name) !== []),
        ];
    }

    private function region(Environment $twig, string $name): string
    {
        $blocks = $this->blocks($name);
        if ($blocks === []) {
            return '';
        }

        return (new BlockRenderer($this->blockTypes, $twig, $this->reusable, $this->logger))->render($blocks, $this->context->languageCode());
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function blocks(string $name): array
    {
        $theme = $this->context->theme;
        if ($theme === null || !array_key_exists($name, $theme->regions())) {
            return [];
        }
        $key = $theme->slug() . '/' . $name . '/' . $this->context->languageCode() . '/' . ($this->context->user === null ? 'guest' : 'user');

        return $this->regions[$key] ??= $this->regionService->visible($theme->slug(), $name, $this->context->languageCode(), $this->context->user !== null);
    }
}
