<?php

declare(strict_types=1);

namespace Cms\Events;

use Psr\Container\ContainerInterface;

/**
 * Named value filters ("seo.meta.resolve", "sitemap.entries", ...).
 *
 * Each callback receives the current value plus any extra arguments and must return
 * the (possibly modified) value. Higher priority runs first.
 */
final class FilterRegistry
{
    /** @var array<string, list<array{priority: int, seq: int, callback: callable|array{0: class-string, 1: string}}>> */
    private array $filters = [];

    private int $sequence = 0;

    public function __construct(private readonly ?ContainerInterface $container = null) {}

    /**
     * @param callable|array{0: class-string, 1: string} $callback
     */
    public function add(string $name, callable|array $callback, int $priority = 0): void
    {
        if (preg_match('/^[a-z0-9_-]+(\.[a-z0-9_-]+)*$/D', $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid filter name "%s".', $name));
        }
        $this->filters[$name][] = ['priority' => $priority, 'seq' => $this->sequence++, 'callback' => $callback];
    }

    public function has(string $name): bool
    {
        return isset($this->filters[$name]);
    }

    public function apply(string $name, mixed $value, mixed ...$args): mixed
    {
        $entries = $this->filters[$name] ?? [];
        usort($entries, static fn(array $a, array $b): int => [$b['priority'], $a['seq']] <=> [$a['priority'], $b['seq']]);

        foreach ($entries as $entry) {
            $value = ($this->resolve($entry['callback']))($value, ...$args);
        }

        return $value;
    }

    /**
     * @param callable|array{0: class-string, 1: string} $callback
     */
    private function resolve(callable|array $callback): callable
    {
        if (is_callable($callback)) {
            return $callback;
        }
        [$class, $method] = $callback;
        $instance = $this->container?->get($class);
        $callable = [$instance, $method];
        if (!is_object($instance) || !is_callable($callable)) {
            throw new \LogicException(sprintf('Filter "%s::%s" is not callable.', $class, $method));
        }

        return $callable;
    }
}
