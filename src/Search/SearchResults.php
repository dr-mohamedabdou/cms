<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Content\Item\ContentItem;
use Cms\Contracts\Search\SearchQuery;

/**
 * One page of search results (ADR-034). Each hit has its item, its live
 * title and a snippet as segments (text and whether it matched), for
 * templates to print escaped; both are empty when the index did not answer. $indexed is false while the index is first being built
 * and the old title-and-excerpt match answered.
 *
 * @internal
 */
final readonly class SearchResults
{
    /**
     * @param list<array{item: ContentItem, title: list<array{text: string, mark: bool}>, snippet: list<array{text: string, mark: bool}>}> $hits
     */
    public function __construct(
        public array $hits,
        public int $total,
        public ?SearchQuery $query,
        public bool $indexed,
        public string $engine,
    ) {}

    public static function none(?SearchQuery $query = null): self
    {
        return new self([], 0, $query, true, DatabaseBackend::KEY);
    }

    /**
     * @return list<ContentItem>
     */
    public function items(): array
    {
        return array_map(static fn(array $hit): ContentItem => $hit['item'], $this->hits);
    }
}
