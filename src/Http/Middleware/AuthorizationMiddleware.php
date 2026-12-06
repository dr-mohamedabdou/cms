<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Cms\Contracts\Auth\PermissionCheckerInterface;
use Cms\Http\Exception\ForbiddenHttpException;
use Cms\Http\Exception\UnauthorizedHttpException;
use Cms\Http\RequestAttribute;
use Cms\Http\Routing\RouteMatch;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Enforces the permission every route declares. Deny by default: a request that
 * reaches this point without a matched route is refused.
 */
final class AuthorizationMiddleware implements MiddlewareInterface
{
    public function __construct(private readonly PermissionCheckerInterface $permissions) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $match = $request->getAttribute(RequestAttribute::ROUTE_MATCH);
        if (!$match instanceof RouteMatch) {
            throw new ForbiddenHttpException();
        }

        $permission = $match->route->permission;
        if (!$this->permissions->isAllowed($request, $permission)) {
            if (!$this->permissions->isAuthenticated($request)) {
                throw new UnauthorizedHttpException();
            }

            throw new ForbiddenHttpException();
        }

        return $handler->handle($request);
    }
}
