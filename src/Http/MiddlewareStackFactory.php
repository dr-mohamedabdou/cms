<?php

declare(strict_types=1);

namespace Cms\Http;

use Cms\Foundation\Application;
use Cms\Http\Middleware\MiddlewareProviderInterface;
use Cms\Http\Middleware\MiddlewareStack;

final class MiddlewareStackFactory
{
    public static function create(Application $app): MiddlewareStack
    {
        $stack = new MiddlewareStack();
        foreach ($app->providersImplementing(MiddlewareProviderInterface::class) as $provider) {
            $provider->middleware($stack);
        }

        return $stack;
    }
}
