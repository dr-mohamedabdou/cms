<?php

declare(strict_types=1);

namespace Cms\Http;

use Cms\Http\Exception\NotFoundHttpException;
use Cms\Http\Routing\RouteMatch;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Innermost handler: resolves the matched route's handler from the container
 * and invokes it with the request.
 */
final class RouteDispatcher implements RequestHandlerInterface
{
    public function __construct(private readonly ContainerInterface $container) {}

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        $match = $request->getAttribute(RequestAttribute::ROUTE_MATCH);
        if (!$match instanceof RouteMatch) {
            throw new NotFoundHttpException();
        }

        $handler = $match->route->handler;
        if (is_array($handler)) {
            [$class, $method] = $handler;
            $instance = $this->container->get($class);
            $callable = [$instance, $method];
            if (!is_object($instance) || !is_callable($callable)) {
                throw new \LogicException(sprintf('Route handler "%s::%s" is not callable.', $class, $method));
            }
            $response = $callable($request);
        } else {
            $instance = $this->container->get($handler);
            if ($instance instanceof RequestHandlerInterface) {
                $response = $instance->handle($request);
            } elseif (is_object($instance) && is_callable($instance)) {
                $response = $instance($request);
            } else {
                throw new \LogicException(sprintf('Route handler "%s" must be invokable or a RequestHandlerInterface.', $handler));
            }
        }

        if (!$response instanceof ResponseInterface) {
            throw new \LogicException(sprintf('Route handler "%s" must return a ResponseInterface.', $match->route->handlerDescription()));
        }

        return $response;
    }
}
