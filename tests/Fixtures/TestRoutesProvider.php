<?php

declare(strict_types=1);

namespace Cms\Tests\Fixtures;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Exception\BadRequestHttpException;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\Route;
use Cms\Http\Routing\RouteCollector;
use Cms\Http\Routing\RouteProviderInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Routes used by HTTP tests to exercise error handling and authorization.
 */
final class TestRoutesProvider implements ServiceProviderInterface, RouteProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function routes(RouteCollector $routes): void
    {
        $routes->get('/_test/page', [self::class, 'page'], permission: Route::PUBLIC);
        $routes->get('/_test/boom', [self::class, 'boom'], permission: Route::PUBLIC);
        $routes->get('/_test/bad', [self::class, 'bad'], permission: Route::PUBLIC);
        $routes->get('/_test/private', [self::class, 'ok'], permission: 'system.settings.manage');
        $routes->get('/_test/members', [self::class, 'ok'], permission: Route::AUTHENTICATED);
        $routes->get('/_test/items/{slug}', [self::class, 'echo'], permission: Route::PUBLIC, name: 'test.item');
        $routes->group('/api/v1/_test', static function (RouteCollector $r): void {
            $r->get('/boom', [self::class, 'boom'], permission: Route::PUBLIC);
        });
    }

    public function page(): ResponseInterface
    {
        return (new Responses(new \Nyholm\Psr7\Factory\Psr17Factory(), new \Nyholm\Psr7\Factory\Psr17Factory()))
            ->html('<!DOCTYPE html><html lang="en"><title>Test</title><p>The application is running.</p></html>');
    }

    public function boom(): ResponseInterface
    {
        throw new \RuntimeException('Secret internal detail: db password is hunter2');
    }

    public function bad(): ResponseInterface
    {
        throw new BadRequestHttpException('The "page" parameter must be a positive integer.');
    }

    public function ok(ServerRequestInterface $request): ResponseInterface
    {
        return (new Responses(new \Nyholm\Psr7\Factory\Psr17Factory(), new \Nyholm\Psr7\Factory\Psr17Factory()))->text('ok');
    }

    public function echo(ServerRequestInterface $request): ResponseInterface
    {
        $slug = $request->getAttribute('slug');

        return (new Responses(new \Nyholm\Psr7\Factory\Psr17Factory(), new \Nyholm\Psr7\Factory\Psr17Factory()))
            ->json(['slug' => is_string($slug) ? $slug : null]);
    }
}
