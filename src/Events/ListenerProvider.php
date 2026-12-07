<?php

declare(strict_types=1);

namespace Cms\Events;

use Cms\Foundation\Application;
use Psr\Container\ContainerInterface;
use Psr\EventDispatcher\ListenerProviderInterface;

/**
 * PSR-14 listener provider.
 *
 * Listeners subscribe to an event class (matching subclasses and interfaces) or to an
 * event name (see NamedEventInterface). Higher priority runs first; equal priorities
 * keep registration order. A listener may be a callable or a lazy [class-string, method]
 * pair resolved from the container at dispatch time.
 */
final class ListenerProvider implements ListenerProviderInterface
{
    /** @var array<string, list<array{priority: int, seq: int, listener: callable|array{0: class-string, 1: string}}>> */
    private array $listeners = [];

    private int $sequence = 0;

    public function __construct(private readonly ?ContainerInterface $container = null) {}

    /**
     * Registers the listeners of every provider that implements EventListenerProviderInterface.
     */
    public static function fromProviders(ContainerInterface $container, Application $app): self
    {
        $provider = new self($container);
        foreach ($app->providersImplementing(EventListenerProviderInterface::class) as $source) {
            foreach ($source->listeners() as $event => $listeners) {
                foreach ($listeners as $listener) {
                    $provider->listen($event, $listener);
                }
            }
        }

        return $provider;
    }

    /**
     * @param callable|array{0: class-string, 1: string} $listener
     */
    public function listen(string $eventClassOrName, callable|array $listener, int $priority = 0): void
    {
        if ($eventClassOrName === '') {
            throw new \InvalidArgumentException('Event name must not be empty.');
        }
        $this->listeners[$eventClassOrName][] = ['priority' => $priority, 'seq' => $this->sequence++, 'listener' => $listener];
    }

    /**
     * @return iterable<callable>
     */
    public function getListenersForEvent(object $event): iterable
    {
        $keys = [$event::class, ...array_values(class_parents($event) ?: []), ...array_values(class_implements($event) ?: [])];
        if ($event instanceof NamedEventInterface) {
            $keys[] = $event->eventName();
        }

        $matched = [];
        foreach (array_unique($keys) as $key) {
            foreach ($this->listeners[$key] ?? [] as $entry) {
                $matched[] = $entry;
            }
        }

        usort($matched, static fn(array $a, array $b): int => [$b['priority'], $a['seq']] <=> [$a['priority'], $b['seq']]);

        foreach ($matched as $entry) {
            yield $this->resolve($entry['listener']);
        }
    }

    /**
     * @param callable|array{0: class-string, 1: string} $listener
     */
    private function resolve(callable|array $listener): callable
    {
        if (is_callable($listener)) {
            return $listener;
        }
        [$class, $method] = $listener;
        if ($this->container === null) {
            throw new \LogicException(sprintf('Cannot resolve lazy listener "%s::%s" without a container.', $class, $method));
        }
        $instance = $this->container->get($class);
        $callable = [$instance, $method];
        if (!is_object($instance) || !is_callable($callable)) {
            throw new \LogicException(sprintf('Listener "%s::%s" is not callable.', $class, $method));
        }

        return $callable;
    }
}
