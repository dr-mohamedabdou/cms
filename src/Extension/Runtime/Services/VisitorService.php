<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Auth\RateLimit\RateLimiter;
use Cms\Extension\Api\Http\Visitor;
use Cms\Foundation\Application;
use Cms\Foundation\RequestContext;
use Cms\Session\CurrentSession;

/**
 * @internal
 */
final readonly class VisitorService implements Visitor
{
    private const string KEY = '/^[a-z0-9_.-]{1,64}$/D';
    private const int MAX_VALUE_BYTES = 65_536;
    private const int MAX_QUERY_LENGTH = 200;

    public function __construct(private string $slug, private Application $app) {}

    public function active(): bool
    {
        return $this->current()->session() !== null;
    }

    public function csrfToken(): string
    {
        return $this->current()->session()?->csrfToken() ?? '';
    }

    public function path(): string
    {
        return $this->current()->path();
    }

    public function query(string $name): string
    {
        if (preg_match(self::KEY, $name) !== 1) {
            throw new \InvalidArgumentException('Query parameter names match /^[a-z0-9_.-]{1,64}$/D.');
        }
        $value = $this->current()->query($name);
        // Control characters never belong in a search box; the length is bounded.
        $value = (string) preg_replace('/[\x00-\x1F\x7F]/u', '', $value);

        return mb_check_encoding($value, 'UTF-8') ? mb_substr($value, 0, self::MAX_QUERY_LENGTH) : '';
    }

    public function url(string $path): string
    {
        if (preg_match('#^/(?![/\\\\])[^\s\\\\]{0,2000}$#D', $path) !== 1) {
            throw new \InvalidArgumentException('Site paths start with a single "/".');
        }

        return $this->current()->basePath() . $path;
    }

    public function get(string $key): mixed
    {
        // The key is checked first: a nullsafe call would skip it without a session.
        $name = $this->key($key);

        return $this->current()->session()?->get($name);
    }

    public function put(string $key, mixed $value): void
    {
        $name = $this->key($key);
        $session = $this->current()->session();
        if ($value === null) {
            $session?->remove($name);

            return;
        }
        if (!self::plain($value)) {
            throw new \InvalidArgumentException('Visitor values are null, scalars or arrays of them.');
        }
        if (strlen(json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)) > self::MAX_VALUE_BYTES) {
            throw new \InvalidArgumentException('Visitor values are at most 64 KiB as JSON.');
        }
        $session?->set($name, $value);
    }

    public function pull(string $key): mixed
    {
        $name = $this->key($key);
        $session = $this->current()->session();
        if ($session === null || !$session->has($name)) {
            return null;
        }
        $value = $session->get($name);
        $session->remove($name);

        return $value;
    }

    public function attempt(string $name, int $max, int $seconds): bool
    {
        if (preg_match(self::KEY, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid attempt name "%s".', $name));
        }
        if ($max < 1 || $max > 10_000 || $seconds < 1 || $seconds > 86_400) {
            throw new \InvalidArgumentException('An attempt allows 1 to 10000 tries within 1 to 86400 seconds.');
        }
        $limiter = $this->app->make(RateLimiter::class);
        $key = 'plugin:' . $this->slug . ':' . $name . ':' . ($this->app->make(RequestContext::class)->clientIp() ?? 'unknown');
        // One atomic count: concurrent requests cannot both slip under the limit.
        return $limiter->hit($key, $seconds) <= $max;
    }

    private function current(): CurrentSession
    {
        return $this->app->make(CurrentSession::class);
    }

    private function key(string $key): string
    {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid visitor key "%s".', $key));
        }

        return 'plugin.' . $this->slug . '.' . $key;
    }

    private static function plain(mixed $value, int $depth = 0): bool
    {
        if ($value === null || is_scalar($value)) {
            return !is_float($value) || is_finite($value);
        }
        if (!is_array($value) || $depth >= 8) {
            return false;
        }
        foreach ($value as $item) {
            if (!self::plain($item, $depth + 1)) {
                return false;
            }
        }

        return true;
    }
}
