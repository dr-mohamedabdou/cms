<?php

declare(strict_types=1);

namespace Cms\Session;

use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;

use function DI\get;

final class SessionServiceProvider implements ServiceProviderInterface, MiddlewareProviderInterface
{
    public function definitions(): array
    {
        return [
            SessionStoreInterface::class => get(FileSessionStore::class),
        ];
    }

    public function middleware(MiddlewareStack $stack): void
    {
        $stack->add(SessionMiddleware::class, MiddlewareStack::SESSION);
        $stack->add(CsrfMiddleware::class, MiddlewareStack::CSRF);
    }
}
