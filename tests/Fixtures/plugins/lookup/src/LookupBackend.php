<?php

declare(strict_types=1);

namespace Fixture\Lookup;

use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Contracts\Search\SearchDocument;
use Cms\Contracts\Search\SearchQuery;
use Cms\Extension\Api\PluginContext;

/**
 * An in-memory engine over the core's terms. Documents live in a static
 * array so that they outlast a test's simulated requests; $failing makes
 * every search throw, as an unreachable server would.
 */
final class LookupBackend implements SearchBackendInterface
{
    /** @var array<string, SearchDocument> */
    public static array $documents = [];

    public static bool $failing = false;

    public static ?string $slug = null;

    public function __construct(PluginContext $context)
    {
        self::$slug = $context->slug();
    }

    public function key(): string
    {
        return 'lookup';
    }

    public function label(): array
    {
        return ['en' => 'Lookup engine', 'ar' => 'محرك البحث التجريبي'];
    }

    public function index(SearchDocument $document): void
    {
        self::$documents[$document->uuid] = $document;
    }

    public function remove(string $uuid): void
    {
        unset(self::$documents[$uuid]);
    }

    public function clear(): void
    {
        self::$documents = [];
    }

    public function search(SearchQuery $query): array
    {
        if (self::$failing) {
            throw new \RuntimeException('Lookup engine unreachable.');
        }
        $scores = [];
        foreach (self::$documents as $uuid => $document) {
            if ($document->language !== $query->language || ($query->types !== [] && !in_array($document->type, $query->types, true))) {
                continue;
            }
            $score = 0;
            foreach ($query->words as $n => $variants) {
                $best = 0;
                foreach ($document->terms as $term => $weight) {
                    $term = (string) $term;
                    foreach ($variants as $variant) {
                        if ($term === $variant || ($query->prefix && $n === array_key_last($query->words) && str_starts_with($term, $variant))) {
                            $best = max($best, $weight);
                        }
                    }
                }
                if ($best === 0) {
                    continue 2;
                }
                $score += $best;
            }
            $scores[$uuid] = $score;
        }
        arsort($scores);

        return array_slice(array_map('strval', array_keys($scores)), 0, $query->limit);
    }
}
