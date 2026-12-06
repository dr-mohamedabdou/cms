<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

/**
 * A route definition.
 *
 * Every route MUST declare the permission required to reach it (SECURITY.md §5):
 * "public", "authenticated" or a dotted permission key. The constructor rejects
 * anything else, so an unprotected route cannot be registered by accident.
 *
 * Handlers are serializable references (no closures) so route tables can be cached:
 *  - "Class"            → invokable class or PSR-15 RequestHandlerInterface
 *  - ["Class", "method"] → method receiving the ServerRequestInterface
 */
final readonly class Route
{
    public const string PUBLIC = 'public';
    public const string AUTHENTICATED = 'authenticated';

    private const string PERMISSION_PATTERN = '/^[a-z][a-z0-9_-]*(\.[a-z0-9_*-]+)*$/D';
    private const string NAME_PATTERN = '/^[a-z0-9][a-z0-9_.-]*$/D';

    /** @var list<string> */
    public array $methods;

    /**
     * @param list<string> $methods
     * @param string|array{0: class-string, 1: string} $handler
     */
    public function __construct(
        array $methods,
        public string $path,
        public string|array $handler,
        public string $permission,
        public ?string $name = null,
    ) {
        if ($methods === []) {
            throw new \InvalidArgumentException('A route needs at least one HTTP method.');
        }
        $normalized = [];
        foreach ($methods as $method) {
            $method = strtoupper($method);
            if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'OPTIONS'], true)) {
                throw new \InvalidArgumentException(sprintf('Unsupported HTTP method "%s".', $method));
            }
            $normalized[] = $method;
        }
        $this->methods = array_values(array_unique($normalized));

        if (!str_starts_with($path, '/')) {
            throw new \InvalidArgumentException(sprintf('Route path "%s" must start with "/".', $path));
        }
        if (preg_match(self::PERMISSION_PATTERN, $permission) !== 1) {
            throw new \InvalidArgumentException(sprintf(
                'Route "%s" must declare a valid permission ("public", "authenticated" or a permission key); got "%s".',
                $path,
                $permission,
            ));
        }
        if ($name !== null && preg_match(self::NAME_PATTERN, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid route name "%s".', $name));
        }
        if (is_array($handler) && (count($handler) !== 2 || !is_string($handler[0]) || !is_string($handler[1]))) {
            throw new \InvalidArgumentException('Array handlers must be [class-string, method].');
        }
    }

    public function isPublic(): bool
    {
        return $this->permission === self::PUBLIC;
    }

    public function handlerDescription(): string
    {
        return is_array($this->handler) ? $this->handler[0] . '::' . $this->handler[1] : $this->handler;
    }
}
