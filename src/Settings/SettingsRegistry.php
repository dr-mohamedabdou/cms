<?php

declare(strict_types=1);

namespace Cms\Settings;

use Cms\Contracts\Validation\ValidationException;
use Cms\Foundation\Application;

/**
 * All known setting definitions. Unknown settings cannot be written.
 */
final class SettingsRegistry
{
    /** @var array<string, SettingDefinition> */
    private array $definitions = [];

    /**
     * @param iterable<SettingDefinition> $definitions
     */
    public function __construct(iterable $definitions = [])
    {
        foreach ($definitions as $definition) {
            $this->define($definition);
        }
    }

    public static function fromProviders(Application $app): self
    {
        $registry = new self();
        foreach ($app->providersImplementing(SettingsProviderInterface::class) as $provider) {
            foreach ($provider->settings() as $definition) {
                $registry->define($definition);
            }
        }

        return $registry;
    }

    public function define(SettingDefinition $definition): void
    {
        if (isset($this->definitions[$definition->id()])) {
            throw new \LogicException(sprintf('Setting "%s" is already defined.', $definition->id()));
        }
        $this->definitions[$definition->id()] = $definition;
    }

    public function get(string $namespace, string $key): SettingDefinition
    {
        return $this->definitions[$namespace . '.' . $key]
            ?? throw ValidationException::single($key, 'validation.unknown_setting');
    }

    /**
     * @return list<SettingDefinition>
     */
    public function inNamespace(string $namespace): array
    {
        return array_values(array_filter($this->definitions, static fn(SettingDefinition $d): bool => $d->namespace === $namespace));
    }
}
