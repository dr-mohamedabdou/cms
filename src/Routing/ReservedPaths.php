<?php

declare(strict_types=1);

namespace Cms\Routing;

use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Http\Routing\Router;

/**
 * First path segments an item's own slug may not take (ADR-027), because
 * something else answers there: search, archives and taxonomy pages in the
 * same language and, for a language without a URL prefix, the other
 * languages' prefixes, the core's own routes and the public directories.
 *
 * @internal
 */
final readonly class ReservedPaths
{
    public const string SEARCH = 'search';

    /** Served by the web server before the application sees the request. */
    private const array DIRECTORIES = ['assets', 'media', 'index.php', 'robots.txt', 'favicon.ico', 'sitemap.xml'];

    public function __construct(
        private Router $router,
        private LanguageUrls $languages,
        private ContentTypeRepository $types,
        private TaxonomyRepository $taxonomies,
    ) {}

    public function isReserved(string $language, string $segment): bool
    {
        return in_array($segment, $this->segments($language), true);
    }

    /**
     * Whether the first segment belongs to the core's own routes or a public
     * directory, in any language: such paths never reach the public site.
     */
    public function isSystem(string $segment): bool
    {
        if (in_array($segment, self::DIRECTORIES, true)) {
            return true;
        }
        foreach ($this->router->routes() as $route) {
            $first = explode('/', ltrim($route->path, '/'))[0];
            if ($first !== '' && !str_starts_with($first, '{') && $first === $segment) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function segments(string $language): array
    {
        $reserved = [self::SEARCH];
        foreach ($this->types->all() as $type) {
            if ($type->isRoutable && $type->hasArchive) {
                $reserved[] = PathBuilder::base($type, $language) ?? $type->key;
            }
        }
        foreach ($this->taxonomies->all() as $taxonomy) {
            $reserved[] = self::taxonomyBase($taxonomy->urlBase, $taxonomy->key, $language);
        }
        if ($this->languages->prefix($language) === '') {
            foreach ($this->languages->languages() as $other) {
                $reserved[] = $other->urlPrefix;
            }
            foreach ($this->router->routes() as $route) {
                $first = explode('/', ltrim($route->path, '/'))[0];
                if ($first !== '' && !str_starts_with($first, '{')) {
                    $reserved[] = $first;
                }
            }
            array_push($reserved, ...self::DIRECTORIES);
        }

        return array_values(array_unique($reserved));
    }

    /**
     * @param array<string, string> $urlBase
     */
    public static function taxonomyBase(array $urlBase, string $key, string $language): string
    {
        $base = $urlBase[$language] ?? null;

        return is_string($base) && $base !== '' ? $base : $key;
    }
}
