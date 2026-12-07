<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

use Cms\Http\Exception\MethodNotAllowedHttpException;
use Cms\Http\Exception\NotFoundHttpException;
use FastRoute\Dispatcher;
use FastRoute\RouteCollector as FastRouteCollector;

use function FastRoute\cachedDispatcher;

/**
 * Matches request paths to routes (FastRoute) and generates URLs from route names.
 *
 * When a cache directory is given, the compiled dispatch table is cached in a file
 * named after a hash of the route table, so it can never go stale.
 */
final class Router
{
    /** @var list<Route> */
    private readonly array $routes;

    /** @var array<string, Route> */
    private readonly array $named;

    private ?Dispatcher $dispatcher = null;

    /**
     * @param list<Route> $routes
     */
    public function __construct(array $routes, private readonly ?string $cacheDirectory = null)
    {
        $named = [];
        foreach ($routes as $route) {
            if ($route->name !== null) {
                $named[$route->name] = $route;
            }
        }
        $this->routes = $routes;
        $this->named = $named;
    }

    /**
     * @return list<Route>
     */
    public function routes(): array
    {
        return $this->routes;
    }

    /**
     * @param string $path raw (percent-encoded) request path, without base path
     */
    public function match(string $method, string $path): RouteMatch
    {
        $method = strtoupper($method);
        $result = $this->dispatcher()->dispatch($method, $path === '' ? '/' : $path);

        switch ($result[0]) {
            case Dispatcher::FOUND:
                /** @var int $index */
                $index = $result[1];
                /** @var array<string, string> $vars */
                $vars = $result[2];
                $parameters = [];
                foreach ($vars as $key => $value) {
                    $parameters[$key] = rawurldecode($value);
                }

                return new RouteMatch($this->routes[$index], $parameters);

            case Dispatcher::METHOD_NOT_ALLOWED:
                /** @var list<string> $matched */
                $matched = $result[1];
                $allowed = array_values(array_unique($matched));
                if (in_array('GET', $allowed, true) && !in_array('HEAD', $allowed, true)) {
                    $allowed[] = 'HEAD';
                }
                // Several routes can match one path (a fallback among them); list each method once, in a stable order.
                sort($allowed);

                throw new MethodNotAllowedHttpException($allowed);

            default:
                throw new NotFoundHttpException();
        }
    }

    public function has(string $name): bool
    {
        return isset($this->named[$name]);
    }

    /**
     * Generates a path (relative to the base path) for a named route.
     *
     * @param array<string, string|int> $parameters
     */
    public function path(string $name, array $parameters = []): string
    {
        $route = $this->named[$name] ?? throw new \InvalidArgumentException(sprintf('Unknown route "%s".', $name));

        $path = preg_replace_callback(
            '/\{([a-zA-Z_][a-zA-Z0-9_]*)(?::[^{}]*(?:\{[^{}]*\}[^{}]*)*)?\}/',
            static function (array $m) use ($parameters, $name): string {
                if (!array_key_exists($m[1], $parameters)) {
                    throw new \InvalidArgumentException(sprintf('Missing parameter "%s" for route "%s".', $m[1], $name));
                }

                return rawurlencode((string) $parameters[$m[1]]);
            },
            $route->path,
        );
        if ($path === null || str_contains($path, '[')) {
            throw new \LogicException(sprintf('Cannot generate a URL for route "%s" (optional segments are not supported).', $name));
        }

        return $path;
    }

    private function dispatcher(): Dispatcher
    {
        if ($this->dispatcher !== null) {
            return $this->dispatcher;
        }

        $signature = hash('sha256', serialize(array_map(
            static fn(Route $r): array => [$r->methods, $r->path],
            $this->routes,
        )));
        $cacheFile = $this->cacheDirectory !== null ? $this->cacheDirectory . '/routes-' . substr($signature, 0, 16) . '.php' : null;
        if ($cacheFile !== null && !is_dir($this->cacheDirectory ?? '')) {
            @mkdir((string) $this->cacheDirectory, 0750, true);
        }

        $routes = $this->routes;

        return $this->dispatcher = cachedDispatcher(
            static function (FastRouteCollector $collector) use ($routes): void {
                foreach ($routes as $index => $route) {
                    $collector->addRoute($route->methods, $route->path, $index);
                }
            },
            [
                'cacheFile' => $cacheFile ?? '',
                'cacheDisabled' => $cacheFile === null,
            ],
        );
    }
}
