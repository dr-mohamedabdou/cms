<?php

declare(strict_types=1);

namespace Cms\Management\Http;

use Cms\Http\RequestAttribute;
use Cms\Http\Routing\RouteMatch;
use Cms\Management\Scopes;
use Psr\Container\ContainerInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Hands /api/manage/v1 requests to ManagementGuard (ADR-030). The guard is
 * resolved only for those paths: it needs the app key and the database,
 * which every other request, the installer's included, must not depend on.
 *
 * @internal
 */
final readonly class ManagementMiddleware implements MiddlewareInterface
{
    public const string PREFIX = '/api/manage/v1/';

    public const string PEER = 'cms.management.peer';

    /**
     * The scope each endpoint needs; null means any active peer.
     *
     * @var array<string, string|null>
     */
    public const array ENDPOINTS = [
        'GET /api/manage/v1/identity' => Scopes::MONITOR,
        'GET /api/manage/v1/health' => Scopes::MONITOR,
        'GET /api/manage/v1/versions' => Scopes::MONITOR,
        'GET /api/manage/v1/backups' => Scopes::MONITOR,
        'GET /api/manage/v1/license' => Scopes::MONITOR,
        'DELETE /api/manage/v1/pairing' => null,
    ];

    public function __construct(private ContainerInterface $container) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $match = $request->getAttribute(RequestAttribute::ROUTE_MATCH);
        $path = $match instanceof RouteMatch ? $match->route->path : '';
        if (!str_starts_with($path, self::PREFIX)) {
            return $handler->handle($request);
        }
        $guard = $this->container->get(ManagementGuard::class);
        if (!$guard instanceof ManagementGuard) {
            throw new \LogicException('The management guard is not available.');
        }

        return $guard->handle($request, $handler, $path);
    }
}
