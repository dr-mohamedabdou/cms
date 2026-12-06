<?php

declare(strict_types=1);

namespace Cms\Content\Field;

use Cms\Contracts\Content\FieldTypeInterface;
use Cms\Contracts\Content\FieldTypeProviderInterface;
use Cms\Foundation\Application;

/**
 * The field types that service providers register.
 *
 * @internal
 */
final class FieldTypeRegistry
{
    private const string NAME = '/^[a-z][a-z0-9_]{0,63}(\/[a-z][a-z0-9_]{0,63})?$/D';

    /** @var array<string, FieldTypeInterface> */
    private array $types = [];

    /**
     * @param iterable<FieldTypeInterface> $types
     */
    public function __construct(iterable $types = [])
    {
        foreach ($types as $type) {
            $this->add($type);
        }
    }

    public static function fromProviders(Application $app): self
    {
        $registry = new self();
        foreach ($app->providersImplementing(FieldTypeProviderInterface::class) as $provider) {
            foreach ($provider->fieldTypes() as $class) {
                $registry->add($app->make($class));
            }
        }

        return $registry;
    }

    public function add(FieldTypeInterface $type): void
    {
        $name = $type->name();
        if (preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid field type name "%s".', $name));
        }
        if (isset($this->types[$name])) {
            throw new \LogicException(sprintf('Field type "%s" is already registered.', $name));
        }
        $this->types[$name] = $type;
    }

    public function has(string $name): bool
    {
        return isset($this->types[$name]);
    }

    public function get(string $name): FieldTypeInterface
    {
        return $this->types[$name] ?? throw new \OutOfBoundsException(sprintf('Unknown field type "%s".', $name));
    }

    /**
     * @return array<string, FieldTypeInterface>
     */
    public function all(): array
    {
        return $this->types;
    }
}
