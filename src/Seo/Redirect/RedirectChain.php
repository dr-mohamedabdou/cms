<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Cms\Contracts\Site\SiteContext;
use Cms\Routing\Resolution;
use Cms\Routing\RouteResolver;

/**
 * Follows redirect chains to find loops (ADR-028): a hop is a managed
 * redirect, or a redirect the router makes itself (an item's old path, a
 * trailing slash, a language prefix). External targets and 410s end a chain.
 *
 * @internal
 */
final readonly class RedirectChain
{
    public const int MAX_HOPS = 10;
    public const string OK = 'ok';
    public const string LOOP = 'loop';
    public const string TOO_LONG = 'too_long';

    public function __construct(
        private RedirectRepository $redirects,
        private RouteResolver $resolver,
        private SiteContext $site,
    ) {}

    /**
     * Follows the chain that starts when $source redirects to $target.
     *
     * @param array{source: string, target: ?string}|null $candidate a redirect being saved, which wins over the stored ones
     * @param int|null $ignoreId a stored redirect to leave out (the one being edited)
     *
     * @return self::OK|self::LOOP|self::TOO_LONG
     */
    public function follow(string $source, ?string $target, ?array $candidate = null, ?int $ignoreId = null): string
    {
        $visited = [RedirectTarget::normalizePath($source) => true];
        $current = $this->internalPath($target);
        for ($hop = 0; $hop <= self::MAX_HOPS; $hop++) {
            if ($current === null) {
                return self::OK;
            }
            $current = RedirectTarget::normalizePath($current);
            if (isset($visited[$current])) {
                return self::LOOP;
            }
            $visited[$current] = true;
            $current = $this->hop($current, $candidate, $ignoreId);
        }

        return self::TOO_LONG;
    }

    /**
     * The decoded site path a target leads to, or null when it leaves the
     * site. An absolute URL to this site counts as the path it names.
     */
    public function internalPath(?string $target): ?string
    {
        if ($target === null || $target === '') {
            return null;
        }
        if (str_starts_with($target, '/')) {
            return rawurldecode(RedirectTarget::split($target)['path']);
        }
        $parts = parse_url($target);
        $site = parse_url($this->site->baseUrl);
        if (!is_array($parts) || !is_array($site) || strtolower($parts['host'] ?? '') !== strtolower($site['host'] ?? '')
            || ($parts['port'] ?? null) !== ($site['port'] ?? null)) {
            return null;
        }
        $base = rtrim($site['path'] ?? '', '/');
        $path = $parts['path'] ?? '/';
        if ($base !== '' && $path !== $base && !str_starts_with($path, $base . '/')) {
            return null;
        }

        return rawurldecode(substr($path, strlen($base)) ?: '/');
    }

    /**
     * @param array{source: string, target: ?string}|null $candidate
     */
    private function hop(string $path, ?array $candidate, ?int $ignoreId): ?string
    {
        if ($candidate !== null && RedirectTarget::normalizePath($candidate['source']) === $path) {
            return $this->internalPath($candidate['target']);
        }
        $stored = $this->redirects->findBySource($path);
        if ($stored !== null && $stored->id !== $ignoreId) {
            return $this->internalPath($stored->target);
        }
        $resolution = $this->resolver->resolve($path);
        if ($resolution->kind === Resolution::REDIRECT && $resolution->location !== null) {
            return rawurldecode(RedirectTarget::split($resolution->location)['path']);
        }

        return null;
    }
}
