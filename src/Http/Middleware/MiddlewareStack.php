<?php

declare(strict_types=1);

namespace Cms\Http\Middleware;

use Psr\Http\Server\MiddlewareInterface;

/**
 * Ordered list of PSR-15 middleware class names. Higher priority = runs earlier
 * (outer layer). Reserved priorities document the planned pipeline
 * (ARCHITECTURE.md §3) so later phases slot in without reordering.
 */
final class MiddlewareStack
{
    public const int REQUEST_ID = 1000;
    public const int SECURITY_HEADERS = 950;
    public const int ERROR_HANDLER = 900;
    public const int MAINTENANCE = 800;
    public const int INSTALL_GUARD = 700;
    public const int SITE_CONTEXT = 600;
    public const int LOCALE = 500;             // Phase 5
    public const int PAGE_CACHE = 450;         // Phase 8: before sessions, so a hit starts none
    public const int SESSION = 400;
    public const int CSRF = 390;
    public const int AUTHENTICATION = 300;
    public const int RATE_LIMIT = 200;         // reserved
    public const int ROUTING = 100;
    public const int AUTHORIZATION = 50;

    /** @var array<class-string<MiddlewareInterface>, array{priority: int, seq: int}> */
    private array $entries = [];

    private int $sequence = 0;

    /**
     * @param class-string<MiddlewareInterface> $middleware
     */
    public function add(string $middleware, int $priority): void
    {
        if (isset($this->entries[$middleware])) {
            throw new \LogicException(sprintf('Middleware "%s" is already registered.', $middleware));
        }
        $this->entries[$middleware] = ['priority' => $priority, 'seq' => $this->sequence++];
    }

    /**
     * @return list<class-string<MiddlewareInterface>> outermost first
     */
    public function all(): array
    {
        $entries = $this->entries;
        uksort($entries, static fn(string $a, string $b): int => [$entries[$b]['priority'], $entries[$a]['seq']] <=> [$entries[$a]['priority'], $entries[$b]['seq']]);

        return array_keys($entries);
    }
}
