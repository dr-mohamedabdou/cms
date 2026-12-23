<?php

declare(strict_types=1);

namespace CmsDirectory;

use Cms\Extension\Api\PluginContext;

/**
 * The live, public departments of one language as a tree (from
 * ContentAccess::tree(), at most 500), for names, links and sub-unit lists.
 */
final readonly class Units
{
    /**
     * @param array<string, UnitView> $units in tree order
     * @param array<string, list<string>> $children
     */
    private function __construct(private array $units, private array $children) {}

    public static function load(PluginContext $context, string $language, ?string $root = null, int $depth = 10): self
    {
        $units = [];
        $children = [];
        foreach ($context->content()->tree(Schema::UNIT, $language, $root, $depth) as $item) {
            $unit = UnitView::from($item);
            if ($unit->uuid !== '') {
                $units[$unit->uuid] = $unit;
                if ($unit->parent !== null) {
                    $children[$unit->parent][] = $unit->uuid;
                }
            }
        }

        return new self($units, $children);
    }

    public function has(string $uuid): bool
    {
        return isset($this->units[$uuid]);
    }

    public function get(string $uuid): ?UnitView
    {
        return $this->units[$uuid] ?? null;
    }

    /**
     * @return list<UnitView>
     */
    public function all(): array
    {
        return array_values($this->units);
    }

    /**
     * @return list<UnitView>
     */
    public function children(string $uuid): array
    {
        return array_values(array_filter(array_map(fn(string $child): ?UnitView => $this->units[$child] ?? null, $this->children[$uuid] ?? [])));
    }

    /**
     * A unit and everything under it, in tree order; null for no unit (no
     * restriction), [] for a unit that is not live and public.
     *
     * @return list<string>|null
     */
    public function subtree(?string $uuid): ?array
    {
        if ($uuid === null) {
            return null;
        }
        if (!isset($this->units[$uuid])) {
            return [];
        }
        $found = [];
        $stack = [$uuid];
        while ($stack !== []) {
            $current = array_shift($stack);
            $found[] = $current;
            array_unshift($stack, ...($this->children[$current] ?? []));
        }

        return $found;
    }

    /**
     * The units within a scope (all when null), with depths counted from the scope.
     *
     * @param list<string>|null $scope
     *
     * @return list<UnitView>
     */
    public function within(?array $scope): array
    {
        return $scope === null ? $this->all() : array_values(array_filter(array_map(fn(string $uuid): ?UnitView => $this->units[$uuid] ?? null, $scope)));
    }
}
