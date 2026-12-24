<?php

declare(strict_types=1);

namespace Cms\Seo;

use Cms\Content\Item\ContentItem;
use Cms\Http\Exception\MethodNotAllowedHttpException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Routing\Router;
use Cms\Routing\LanguageUrls;
use Cms\Routing\ReservedPaths;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;
use Cms\Seo\Redirect\RedirectRepository;
use Cms\Seo\Redirect\RedirectTarget;
use Psr\Clock\ClockInterface;

/**
 * What a site path leads to, for link checks (ADR-041), without side
 * effects: no redirect hit is counted and nothing is rendered. Managed
 * redirects win over content, as on the public site.
 */
final readonly class PathInspector
{
    public const string OK = 'ok';
    public const string REDIRECT = 'redirect';
    public const string GONE = 'gone';
    public const string UNAVAILABLE = 'unavailable';
    public const string MISSING = 'missing';

    private const int MAX_LENGTH = 2048;

    public function __construct(
        private Router $router,
        private ReservedPaths $reserved,
        private RouteResolver $resolver,
        private RedirectRepository $redirects,
        private ClockInterface $clock,
    ) {}

    /**
     * @return array{status: string, item: ?string, target: ?string}
     */
    public function inspect(string $path): array
    {
        $path = trim($path);
        if (!str_starts_with($path, '/') || str_starts_with($path, '//') || strlen($path) > self::MAX_LENGTH || preg_match('/[\x00-\x20\x7f]/', $path) === 1) {
            return self::result(self::MISSING);
        }
        $path = (string) preg_replace('/[?#].*$/sD', '', $path);
        $decoded = RedirectTarget::normalizePath(rawurldecode($path));
        if ($decoded === '/') {
            return self::result(self::OK);
        }
        if ($this->isOwnRoute($decoded)) {
            return self::result(self::OK);
        }
        $redirect = $this->redirects->findBySource($decoded);
        if ($redirect !== null) {
            return $redirect->target === null ? self::result(self::GONE) : self::result(self::REDIRECT, target: $redirect->target);
        }
        $resolution = $this->resolver->resolve($decoded);

        return match ($resolution->kind) {
            Resolution::REDIRECT => self::result(self::REDIRECT, target: $resolution->location === null ? null : rawurldecode($resolution->location)),
            Resolution::ITEM => $resolution->item === null ? self::result(self::MISSING) : $this->item($resolution->item),
            Resolution::NOT_FOUND => $this->reserved->isSystem(explode('/', ltrim($decoded, '/'))[0]) ? self::result(self::OK) : self::result(self::MISSING),
            default => self::result(self::OK),
        };
    }

    /** A route other than the public site's fallback (a plugin's page, a feed, a file). */
    private function isOwnRoute(string $decoded): bool
    {
        $encoded = LanguageUrls::encode($decoded);
        try {
            $route = $this->router->match('GET', $encoded)->route;
        } catch (MethodNotAllowedHttpException) {
            return true;
        } catch (NotFoundHttpException) {
            return false;
        }

        return !in_array($route->name, ['home', 'frontend'], true);
    }

    /**
     * @return array{status: string, item: ?string, target: ?string}
     */
    private function item(ContentItem $item): array
    {
        $shown = !$item->isTrashed() && $item->isLive($this->clock->now()) && $item->visibility === 'public';

        return self::result($shown ? self::OK : self::UNAVAILABLE, $item->uuid);
    }

    /**
     * @return array{status: string, item: ?string, target: ?string}
     */
    private static function result(string $status, ?string $item = null, ?string $target = null): array
    {
        return ['status' => $status, 'item' => $item, 'target' => $target];
    }
}
