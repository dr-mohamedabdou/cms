<?php

declare(strict_types=1);

namespace Cms\Settings;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Reads and writes typed, namespaced settings (ARCHITECTURE.md §6.11).
 * Autoloaded settings are fetched in one query on first use; any other
 * setting is fetched once and then kept for the rest of the request.
 */
final class SettingsService
{
    public const string PERMISSION = 'system.settings.manage';

    /** @var array<string, mixed>|null */
    private ?array $cache = null;

    public function __construct(
        private readonly SettingsRepository $repository,
        private readonly SettingsRegistry $registry,
        private readonly AuthorizerInterface $authorizer,
        private readonly ClockInterface $clock,
        private readonly Connection $connection,
        private readonly AuditLoggerInterface $audit,
        private readonly EventDispatcherInterface $events,
    ) {}

    public function get(string $namespace, string $key): mixed
    {
        $definition = $this->registry->get($namespace, $key);
        $this->cache ??= $this->repository->autoloaded();
        if (array_key_exists($definition->id(), $this->cache)) {
            $value = $this->cache[$definition->id()];
        } else {
            $stored = $this->repository->find($namespace, $key);
            $value = $stored['found'] ? $stored['value'] : $definition->default;
            $this->cache[$definition->id()] = $value;
        }

        try {
            return $value === null ? null : $definition->normalize($value);
        } catch (ValidationException) {
            // A stored value that no longer matches its schema falls back to the default.
            return $definition->default;
        }
    }

    public function string(string $namespace, string $key): string
    {
        $value = $this->get($namespace, $key);

        return is_string($value) ? $value : '';
    }

    /**
     * @return list<string>
     */
    public function stringList(string $namespace, string $key): array
    {
        $value = $this->get($namespace, $key);

        return is_array($value) ? array_values(array_filter($value, is_string(...))) : [];
    }

    /**
     * @throws ValidationException
     */
    public function set(string $namespace, string $key, mixed $value): void
    {
        $this->setMany($namespace, [$key => $value]);
    }

    /**
     * Validates every value first, then writes them in one transaction.
     *
     * @param array<string, mixed> $values key => value
     *
     * @throws ValidationException
     */
    public function setMany(string $namespace, array $values, string $permission = self::PERMISSION): void
    {
        $this->authorizer->authorize($permission);

        $normalized = [];
        $errors = [];
        foreach ($values as $key => $value) {
            try {
                $definition = $this->registry->get($namespace, $key);
                $normalized[$key] = [$definition, $definition->normalize($value)];
            } catch (ValidationException $e) {
                $errors += $e->errors;
            }
        }
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $now = $this->clock->now();
        $this->connection->transaction(function () use ($namespace, $normalized, $now): void {
            foreach ($normalized as $key => [$definition, $value]) {
                $this->repository->save($namespace, $key, $value, $definition->autoload, $now);
            }
        });
        $this->cache = null;
        // After the commit: the audit log never records a change that was rolled back.
        $this->audit->record('settings.updated', 'settings', $namespace, ['values' => array_map(static fn(array $pair): mixed => $pair[1], $normalized)]);
        $this->events->dispatch(new SettingsChanged($namespace, array_keys($normalized)));
    }
}
