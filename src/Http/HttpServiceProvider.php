<?php

declare(strict_types=1);

namespace Cms\Http;

use Cms\Contracts\Auth\PermissionCheckerInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Authorization\PublicOnlyPermissionChecker;
use Cms\Http\Middleware\AuthorizationMiddleware;
use Cms\Http\Middleware\ErrorHandlerMiddleware;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;
use Cms\Http\Middleware\RequestIdMiddleware;
use Cms\Http\Middleware\RoutingMiddleware;
use Cms\Http\Middleware\SecurityHeadersMiddleware;
use Cms\Http\Response\Responses;
use Cms\Http\Routing\Router;
use Cms\Http\Routing\RouterFactory;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestFactoryInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileFactoryInterface;
use Psr\Http\Message\UriFactoryInterface;

use function DI\autowire;
use function DI\factory;
use function DI\get;

final class HttpServiceProvider implements ServiceProviderInterface, MiddlewareProviderInterface
{
    public function definitions(): array
    {
        return [
            Psr17Factory::class => autowire(),
            ResponseFactoryInterface::class => get(Psr17Factory::class),
            StreamFactoryInterface::class => get(Psr17Factory::class),
            ServerRequestFactoryInterface::class => get(Psr17Factory::class),
            UriFactoryInterface::class => get(Psr17Factory::class),
            UploadedFileFactoryInterface::class => get(Psr17Factory::class),
            Responses::class => autowire(),
            Router::class => factory([RouterFactory::class, 'create']),
            MiddlewareStack::class => factory([MiddlewareStackFactory::class, 'create']),
            HttpKernel::class => autowire(),
            RouteDispatcher::class => autowire(),
            // Replaced by the RBAC implementation in Phase 4.
            PermissionCheckerInterface::class => get(PublicOnlyPermissionChecker::class),
        ];
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(RequestIdMiddleware::class, MiddlewareStack::REQUEST_ID);
        $stack->add(SecurityHeadersMiddleware::class, MiddlewareStack::SECURITY_HEADERS);
        $stack->add(ErrorHandlerMiddleware::class, MiddlewareStack::ERROR_HANDLER);
        $stack->add(RoutingMiddleware::class, MiddlewareStack::ROUTING);
        $stack->add(AuthorizationMiddleware::class, MiddlewareStack::AUTHORIZATION);
    }
}
