<?php

declare(strict_types=1);

namespace Cms\Contracts\Site;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Resolves the SiteContext. Release 1: one installation serves one site, so the
 * single-site resolver ignores the request. The request parameter keeps the seam
 * for a future resolver without changing callers (ADR-004).
 */
interface SiteContextResolverInterface
{
    /** The site context for a request (or for the console when there is none). */
    public function resolve(?ServerRequestInterface $request = null): SiteContext;
}
