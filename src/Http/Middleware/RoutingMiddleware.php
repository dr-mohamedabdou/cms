<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Cms\Http\RequestAttribute;
use Cms\Http\Routing\BasePath;
use Cms\Http\Routing\Router;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Matches the route and stores it (plus its parameters) as request attributes.
 * Not-found and method-not-allowed errors propagate as HTTP exceptions.
 */
final class RoutingMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly Router $router) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = $request->getMethod();
        $match = $this->router->match($method === 'HEAD' ? 'GET' : $method, BasePath::routePath($request));

        $request = $request->withAttribute(RequestAttribute::ROUTE_MATCH, $match);
        foreach ($match->parameters as $name => $value) {
            $request = $request->withAttribute($name, $value);
        }

        return $handler->handle($request);
    }
}
