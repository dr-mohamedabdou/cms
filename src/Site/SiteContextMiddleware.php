<?php

declare(strict_types=1);

namespace Cms\Site;

use Cms\Contracts\Site\SiteContextResolverInterface;
use Cms\Http\RequestAttribute;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Attaches the resolved SiteContext to the request (attribute cms.site).
 */
final readonly class SiteContextMiddleware implements MiddlewareInterface
{
    public function __construct(private SiteContextResolverInterface $resolver) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request->withAttribute(RequestAttribute::SITE, $this->resolver->resolve($request)));
    }
}
