<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Site\SiteContextResolverInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;

use function DI\factory;
use function DI\get;

final class SiteServiceProvider implements ServiceProviderInterface, MiddlewareProviderInterface
{
    public function definitions(): array
    {
        return [
            SiteContextResolverInterface::class => get(SingleSiteContextResolver::class),
            SiteContext::class => factory(static fn(SiteContextResolverInterface $resolver): SiteContext => $resolver->resolve()),
        ];
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(SiteContextMiddleware::class, MiddlewareStack::SITE_CONTEXT);
    }
}
