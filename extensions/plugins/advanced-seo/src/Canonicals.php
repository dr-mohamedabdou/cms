<?php

declare(strict_types=1);

namespace CmsAdvancedSeo;

use Cms\Extension\Api\PluginContext;

/**
 * Canonical address mappings (ADR-041): a live item's canonical address is
 * another live item of the site or an https address elsewhere.
 *
 * @phpstan-type Mapping array{id: int, item: string, target_item: ?string, target_url: ?string}
 */
final readonly class Canonicals
{
    /** Mappings a site may hold. */
    public const int MAX = 500;

    public function __construct(private PluginContext $context) {}

    /**
     * @return Mapping|null
     */
    public function forItem(string $item): ?array
    {
        $row = $this->context->database()->table('canonicals')->where('item', $item)->first();

        return $row === null ? null : self::mapping($row);
    }

    /**
     * @return list<Mapping> oldest first
     */
    public function all(): array
    {
        return array_values(array_map(self::mapping(...), $this->context->database()->table('canonicals')->orderBy('id')->limit(self::MAX)->get()));
    }

    public function count(): int
    {
        return $this->context->database()->table('canonicals')->count();
    }

    /**
     * The absolute address a mapping points to, or null when its target
     * item is no longer live.
     *
     * @param Mapping $mapping
     */
    public function address(array $mapping): ?string
    {
        if ($mapping['target_url'] !== null) {
            return $mapping['target_url'];
        }
        $target = $mapping['target_item'] === null ? null : $this->context->content()->live($mapping['target_item']);
        $path = is_array($target) && is_string($target['path'] ?? null) ? $target['path'] : null;

        return $path === null ? null : $this->context->site()->url($path);
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return Mapping
     */
    private static function mapping(array $row): array
    {
        return [
            'id' => is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0,
            'item' => is_string($row['item'] ?? null) ? $row['item'] : '',
            'target_item' => is_string($row['target_item'] ?? null) ? $row['target_item'] : null,
            'target_url' => is_string($row['target_url'] ?? null) ? $row['target_url'] : null,
        ];
    }
}
