<?php

declare(strict_types=1);

namespace Cms\Content\Block;

use Cms\Contracts\Content\BlockTypeInterface;
use Cms\Contracts\Content\BlockTypeProviderInterface;
use Cms\Foundation\Application;

/**
 * The block types that service providers register.
 *
 * @internal
 */
final class BlockTypeRegistry
{
    private const string NAME = '/^[a-z][a-z0-9_]{0,63}(\/[a-z][a-z0-9_]{0,63})?$/D';

    /** @var array<string, BlockTypeInterface> */
    private array $types = [];

    /**
     * @param iterable<BlockTypeInterface> $types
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
        foreach ($app->providersImplementing(BlockTypeProviderInterface::class) as $provider) {
            foreach ($provider->blockTypes() as $class) {
                $registry->add($app->make($class));
            }
        }

        return $registry;
    }

    public function add(BlockTypeInterface $type): void
    {
        $name = $type->name();
        if (preg_match(self::NAME, $name) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid block type name "%s".', $name));
        }
        if (isset($this->types[$name])) {
            throw new \LogicException(sprintf('Block type "%s" is already registered.', $name));
        }
        $this->types[$name] = $type;
    }

    public function has(string $name): bool
    {
        return isset($this->types[$name]);
    }

    public function get(string $name): BlockTypeInterface
    {
        return $this->types[$name] ?? throw new \OutOfBoundsException(sprintf('Unknown block type "%s".', $name));
    }

    /**
     * @return array<string, BlockTypeInterface>
     */
    public function all(): array
    {
        return $this->types;
    }

    /**
     * Block types allowed directly inside $parent, or at the top level when $parent is null.
     *
     * @return list<string>
     */
    public function allowedIn(?string $parent): array
    {
        $allowed = [];
        $parentType = $parent === null ? null : ($this->types[$parent] ?? null);
        foreach ($this->types as $name => $type) {
            if ($this->isAllowed($type, $parentType)) {
                $allowed[] = $name;
            }
        }

        return $allowed;
    }

    public function isAllowed(BlockTypeInterface $type, ?BlockTypeInterface $parent): bool
    {
        $parents = $type->parents();
        if ($parent === null) {
            return $parents === null;
        }
        $children = $parent->children();

        return $children !== null && in_array($type->name(), $children, true) && ($parents === null || in_array($parent->name(), $parents, true));
    }
}
