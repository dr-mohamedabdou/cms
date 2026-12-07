<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

/**
 * Collects routes from route providers.
 *
 * The `permission` argument has no default on purpose: forgetting it is a
 * compile-time error rather than an unprotected endpoint.
 */
final class RouteCollector
{
    /** @var list<Route> */
    private array $routes = [];

    /** @var list<Route> */
    private array $fallbacks = [];

    /** @var array<string, true> */
    private array $names = [];

    private string $prefix = '';

    /**
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function get(string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        return $this->add(['GET'], $path, $handler, $permission, $name);
    }

    /**
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function post(string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        return $this->add(['POST'], $path, $handler, $permission, $name);
    }

    /**
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function put(string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        return $this->add(['PUT'], $path, $handler, $permission, $name);
    }

    /**
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function patch(string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        return $this->add(['PATCH'], $path, $handler, $permission, $name);
    }

    /**
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function delete(string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        return $this->add(['DELETE'], $path, $handler, $permission, $name);
    }

    /**
     * @param list<string> $methods
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function add(array $methods, string $path, string|array $handler, string $permission, ?string $name = null): Route
    {
        $fullPath = $this->prefix . ($path === '/' && $this->prefix !== '' ? '' : $path);
        $route = new Route($methods, $fullPath === '' ? '/' : $fullPath, $handler, $permission, $name);

        if ($name !== null) {
            if (isset($this->names[$name])) {
                throw new \LogicException(sprintf('Duplicate route name "%s".', $name));
            }
            $this->names[$name] = true;
        }
        $this->routes[] = $route;

        return $route;
    }

    /**
     * A route matched only after every other route, whichever provider
     * registered it (the public site's catch-all, ADR-027).
     *
     * @param list<string> $methods
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function fallback(array $methods, string $path, string|array $handler, string $permission, string $name): Route
    {
        $route = $this->add($methods, $path, $handler, $permission, $name);
        array_pop($this->routes);
        $this->fallbacks[] = $route;

        return $route;
    }

    /**
     * @param callable(self): void $callback
     */
    public function group(string $prefix, callable $callback): void
    {
        if (!str_starts_with($prefix, '/') || str_ends_with($prefix, '/')) {
            throw new \InvalidArgumentException('Group prefixes must start with "/" and not end with "/".');
        }
        $previous = $this->prefix;
        $this->prefix = $previous . $prefix;
        try {
            $callback($this);
        } finally {
            $this->prefix = $previous;
        }
    }

    /**
     * @return list<Route>
     */
    public function routes(): array
    {
        return [...$this->routes, ...$this->fallbacks];
    }
}
