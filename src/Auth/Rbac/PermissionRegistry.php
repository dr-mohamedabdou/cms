<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Contracts\Auth\PermissionDefinition;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Application;

final class PermissionRegistry
{
    /** @var array<string, PermissionDefinition> */
    private array $definitions = [];

    /** @var array<string, string> key => source */
    private array $sources = [];

    /**
     * @param iterable<PermissionDefinition> $definitions
     */
    public function __construct(iterable $definitions = [], string $source = 'core')
    {
        foreach ($definitions as $definition) {
            $this->define($definition, $source);
        }
    }

    public static function fromProviders(Application $app): self
    {
        $registry = new self();
        foreach ($app->providersImplementing(PermissionProviderInterface::class) as $provider) {
            $source = str_starts_with($provider::class, 'Cms\\') ? 'core' : $provider::class;
            foreach ($provider->permissions() as $definition) {
                $registry->define($definition, $provider instanceof PermissionSourceProviderInterface ? $provider->permissionSource($definition->key) : $source);
            }
        }

        return $registry;
    }

    public function define(PermissionDefinition $definition, string $source = 'core'): void
    {
        if (isset($this->definitions[$definition->key])) {
            throw new \LogicException(sprintf('Permission "%s" is already defined.', $definition->key));
        }
        $this->definitions[$definition->key] = $definition;
        $this->sources[$definition->key] = substr($source, 0, 96);
    }

    public function has(string $key): bool
    {
        return isset($this->definitions[$key]);
    }

    public function get(string $key): PermissionDefinition
    {
        return $this->definitions[$key] ?? throw new \OutOfBoundsException(sprintf('Unknown permission "%s".', $key));
    }

    public function source(string $key): string
    {
        return $this->sources[$key] ?? 'core';
    }

    /**
     * @return array<string, PermissionDefinition>
     */
    public function all(): array
    {
        return $this->definitions;
    }
}
