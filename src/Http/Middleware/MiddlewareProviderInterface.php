<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

/**
 * Implemented by service providers that contribute HTTP middleware.
 */
interface MiddlewareProviderInterface
{
    public function middleware(MiddlewareStack $stack): void;
}
