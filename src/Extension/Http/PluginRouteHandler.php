<?php

declare(strict_types=1);

namespace Cms\Extension\Http;

use Cms\Extension\Runtime\PluginRuntime;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\RequestAttribute;
use Cms\Http\Routing\RouteMatch;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Runs a plugin route: the router has already checked its permission (and
 * CSRF for state changes outside /api/). The route's name identifies the
 * plugin's handler, so route tables stay cacheable.
 *
 * @internal
 */
final readonly class PluginRouteHandler implements RequestHandlerInterface
{
    public function __construct(private PluginRuntime $runtime) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $match = $request->getAttribute(RequestAttribute::ROUTE_MATCH);
        $name = $match instanceof RouteMatch ? $match->route->name : null;
        $target = $name === null ? null : $this->runtime->provider()?->routeTarget($name);
        if ($target === null) {
            throw new NotFoundHttpException();
        }
        $instance = $this->runtime->handler($target['handler']);
        $method = $target['handler'][1];
        if (!method_exists($instance, $method)) {
            throw new \LogicException(sprintf('Plugin route handler "%s::%s" does not exist.', $target['handler'][0], $method));
        }
        $response = $instance->{$method}($request, $this->runtime->context($target['plugin']));
        if (!$response instanceof ResponseInterface) {
            throw new \LogicException(sprintf('Plugin route handler "%s::%s" must return a response.', $target['handler'][0], $method));
        }

        return $response;
    }
}
