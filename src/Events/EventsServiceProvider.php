<?php

declare(strict_types=1);

namespace Cms\Events;

use Cms\Foundation\Container\ServiceProviderInterface;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

use function DI\autowire;
use function DI\get;

final class EventsServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            // Optional constructor parameters are not autowired by PHP-DI; pass the container explicitly.
            ListenerProvider::class => autowire()->constructorParameter('container', get(ContainerInterface::class)),
            ListenerProviderInterface::class => get(ListenerProvider::class),
            EventDispatcher::class => autowire(),
            EventDispatcherInterface::class => get(EventDispatcher::class),
            FilterRegistry::class => autowire()->constructorParameter('container', get(ContainerInterface::class)),
        ];
    }
}
