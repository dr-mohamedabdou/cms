<?php

declare(strict_types=1);

namespace Cms\Health;

/**
 * The outcome of one health check. The message is a translation key under
 * "health.check.{name}." with its parameters; `value` is a machine-readable
 * measurement for the management API (milliseconds, bytes, a count…).
 *
 * @internal
 */
final readonly class CheckResult
{
    /**
     * @param array<string, string|int|float> $parameters
     */
    public function __construct(
        public string $name,
        public HealthStatus $status,
        public string $message,
        public array $parameters = [],
        public int|float|string|null $value = null,
    ) {}

    /**
     * @param array<string, string|int|float> $parameters
     */
    public static function ok(string $name, string $message, array $parameters = [], int|float|string|null $value = null): self
    {
        return new self($name, HealthStatus::Ok, $message, $parameters, $value);
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    public static function warn(string $name, string $message, array $parameters = [], int|float|string|null $value = null): self
    {
        return new self($name, HealthStatus::Warn, $message, $parameters, $value);
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    public static function fail(string $name, string $message, array $parameters = [], int|float|string|null $value = null): self
    {
        return new self($name, HealthStatus::Fail, $message, $parameters, $value);
    }

    /** The translation key of the message. */
    public function messageKey(): string
    {
        return 'health.check.' . $this->name . '.' . $this->message;
    }

    /**
     * @return array{name: string, status: string, message: string, parameters: array<string, string|int|float>, value: int|float|string|null}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'status' => $this->status->value, 'message' => $this->message, 'parameters' => $this->parameters, 'value' => $this->value];
    }

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(array $data): ?self
    {
        $status = is_string($data['status'] ?? null) ? HealthStatus::tryFrom($data['status']) : null;
        if ($status === null || !is_string($data['name'] ?? null) || !is_string($data['message'] ?? null)) {
            return null;
        }
        $parameters = [];
        foreach (is_array($data['parameters'] ?? null) ? $data['parameters'] : [] as $key => $parameter) {
            if (is_string($key) && (is_string($parameter) || is_int($parameter) || is_float($parameter))) {
                $parameters[$key] = $parameter;
            }
        }
        $value = $data['value'] ?? null;

        return new self($data['name'], $status, $data['message'], $parameters, is_int($value) || is_float($value) || is_string($value) ? $value : null);
    }
}
