<?php

declare(strict_types=1);

namespace Cms\Session;

/**
 * Server-side session data for one browser. Keys starting with "_" are reserved
 * for the framework (CSRF token, timestamps).
 */
final class Session
{
    public const string CSRF_KEY = '_csrf';

    private bool $dirty = false;
    private bool $regenerate = false;

    /**
     * @param array<string, mixed> $data
     */
    public function __construct(private string $id, private array $data, private readonly bool $isNew) {}

    public function id(): string
    {
        return $this->id;
    }

    public function isNew(): bool
    {
        return $this->isNew;
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return array_key_exists($key, $this->data) ? $this->data[$key] : $default;
    }

    public function has(string $key): bool
    {
        return array_key_exists($key, $this->data);
    }

    public function set(string $key, mixed $value): void
    {
        $this->data[$key] = $value;
        $this->dirty = true;
    }

    public function remove(string $key): void
    {
        if (array_key_exists($key, $this->data)) {
            unset($this->data[$key]);
            $this->dirty = true;
        }
    }

    /**
     * @return array<string, mixed>
     */
    public function all(): array
    {
        return $this->data;
    }

    /**
     * Issues a new session ID (keeping the data) to prevent session fixation.
     * Call on sign-in and on every privilege change.
     */
    public function regenerate(): void
    {
        $this->regenerate = true;
        $this->dirty = true;
        // A fresh CSRF token for the new privilege level.
        unset($this->data[self::CSRF_KEY]);
    }

    /** Clears all data and issues a new ID (sign-out). */
    public function invalidate(): void
    {
        $this->data = [];
        $this->regenerate();
    }

    public function csrfToken(): string
    {
        $token = $this->data[self::CSRF_KEY] ?? null;
        if (!is_string($token) || strlen($token) !== 64) {
            $token = bin2hex(random_bytes(32));
            $this->set(self::CSRF_KEY, $token);
        }

        return $token;
    }

    public function isDirty(): bool
    {
        return $this->dirty;
    }

    /** @internal used by SessionManager */
    public function needsRegeneration(): bool
    {
        return $this->regenerate;
    }

    /** @internal used by SessionManager */
    public function assignId(string $id): void
    {
        $this->id = $id;
        $this->regenerate = false;
    }
}
