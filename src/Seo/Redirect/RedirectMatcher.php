<?php

declare(strict_types=1);

namespace Cms\Seo\Redirect;

use Psr\Log\LoggerInterface;

/**
 * Finds the managed redirect for a public request (ADR-028). Managed
 * redirects are checked before content. A redirect whose chain would come
 * back to the requested path, a loop made later by content changes, is
 * ignored and logged, so visitors never loop.
 */
final readonly class RedirectMatcher
{
    public function __construct(
        private RedirectRepository $redirects,
        private RedirectChain $chain,
        private LoggerInterface $logger,
    ) {}

    /**
     * @param string $path the decoded request path, without the base path
     */
    public function match(string $path): ?Redirect
    {
        if (strlen($path) > RedirectTarget::MAX_SOURCE * 4) {
            return null;
        }
        $path = RedirectTarget::normalizePath($path);
        if ($path === '/') {
            return null;
        }
        $redirect = $this->redirects->findBySource($path);
        if ($redirect === null) {
            return null;
        }
        if ($redirect->target !== null && $this->chain->follow($path, $redirect->target) === RedirectChain::LOOP) {
            $this->logger->warning('A redirect loop was ignored.', ['redirect' => $redirect->uuid, 'source' => $path]);

            return null;
        }
        $this->redirects->recordHit($redirect->id);

        return $redirect;
    }
}
