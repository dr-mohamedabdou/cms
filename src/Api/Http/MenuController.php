<?php

declare(strict_types=1);

namespace Cms\Api\Http;

use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Response\Responses;
use Cms\I18n\LanguageRepository;
use Cms\Menus\MenuRepository;
use Cms\Menus\MenuTree;
use Cms\Theme\RenderContext;
use Cms\Theme\ThemeRegistry;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * /api/v1/menus/{location}: the menu assigned to a location of the active
 * theme, as an anonymous visitor sees it. URLs are site-relative.
 */
final readonly class MenuController
{
    public function __construct(
        private ApiRequest $api,
        private Responses $responses,
        private ThemeRegistry $themes,
        private MenuRepository $menus,
        private MenuTree $tree,
        private RenderContext $context,
        private LanguageRepository $languages,
    ) {}

    public function show(ServerRequestInterface $request): ResponseInterface
    {
        $location = $this->api->parameter($request, 'location');
        $language = $this->api->language($request);
        $theme = $this->themes->active();
        if ($theme === null || !array_key_exists($location, $theme->menuLocations())) {
            throw new NotFoundHttpException();
        }
        $menuId = $this->menus->assignments($theme->slug(), $language)[$location] ?? null;
        $this->context->theme = $theme;
        $this->context->language = $this->languages->find($language);
        $this->context->basePath = '';
        $this->context->path = '';
        $this->context->user = null;
        $this->context->staff = false;
        $items = $menuId === null ? [] : self::strip($this->tree->build($menuId));

        return $this->responses->json(['data' => ['location' => $location, 'language' => $language, 'items' => $items]]);
    }

    /**
     * @param array<mixed> $nodes
     *
     * @return list<array<string, mixed>>
     */
    private static function strip(array $nodes): array
    {
        $result = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            $children = $node['children'] ?? [];
            $result[] = [
                'label' => $node['label'] ?? '',
                'url' => $node['url'] ?? null,
                'new_tab' => $node['new_tab'] ?? false,
                'children' => is_array($children) ? self::strip($children) : [],
            ];
        }

        return $result;
    }
}
