<?php

declare(strict_types=1);

namespace Cms\Foundation\Config;

/**
 * Immutable, file-based configuration (infrastructure and secrets).
 *
 * Site behaviour that administrators edit lives in the settings table (Phase 3), not here.
 * Keys use dot notation: "database.host".
 */
final class Config
{
    /**
     * @param array<string, mixed> $items
     */
    public function __construct(private readonly array $items) {}

    public function has(string $key): bool
    {
        $found = false;
        $this->find($key, $found);

        return $found;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        $found = false;
        $value = $this->find($key, $found);

        return $found ? $value : $default;
    }

    public function string(string $key, string $default = ''): string
    {
        $value = $this->get($key, $default);
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if ($value === null) {
            return $default;
        }

        throw new ConfigException(sprintf('Config "%s" must be a string, %s given.', $key, get_debug_type($value)));
    }

    public function int(string $key, int $default = 0): int
    {
        $value = $this->get($key, $default);
        if (is_int($value)) {
            return $value;
        }
        if (is_string($value) && preg_match('/^-?\d+$/D', $value) === 1) {
            return (int) $value;
        }
        if ($value === null) {
            return $default;
        }

        throw new ConfigException(sprintf('Config "%s" must be an integer, %s given.', $key, get_debug_type($value)));
    }

    public function bool(string $key, bool $default = false): bool
    {
        $value = $this->get($key, $default);
        if (is_bool($value)) {
            return $value;
        }
        if ($value === null) {
            return $default;
        }
        if (is_int($value) || is_string($value)) {
            $parsed = filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);
            if ($parsed !== null) {
                return $parsed;
            }
        }

        throw new ConfigException(sprintf('Config "%s" must be a boolean, %s given.', $key, get_debug_type($value)));
    }

    /**
     * @param array<array-key, mixed> $default
     *
     * @return array<array-key, mixed>
     */
    public function array(string $key, array $default = []): array
    {
        $value = $this->get($key, $default);
        if (is_array($value)) {
            return $value;
        }
        if ($value === null) {
            return $default;
        }

        throw new ConfigException(sprintf('Config "%s" must be an array, %s given.', $key, get_debug_type($value)));
    }

    /**
     * @return list<string>
     */
    public function stringList(string $key): array
    {
        $list = [];
        foreach ($this->array($key) as $item) {
            if (!is_string($item)) {
                throw new ConfigException(sprintf('Config "%s" must be a list of strings.', $key));
            }
            $list[] = $item;
        }

        return $list;
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->items;
    }

    private function find(string $key, bool &$found): mixed
    {
        $found = false;
        $current = $this->items;
        foreach (explode('.', $key) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }
            $current = $current[$segment];
        }
        $found = true;

        return $current;
    }
}
