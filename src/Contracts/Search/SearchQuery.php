<?php

declare(strict_types=1);

namespace Cms\Contracts\Search;

/**
 * A visitor's query, already through the core's text pipeline (ADR-034).
 * Each entry of $words lists the forms one query word may match (the word
 * and its stem); a document matches when every word matches. When $prefix
 * is true the last word also matches terms that start with it.
 */
final readonly class SearchQuery
{
    /**
     * @param list<list<string>> $words
     * @param list<string> $types content type keys; [] for every type
     */
    public function __construct(
        public string $text,
        public string $language,
        public array $words,
        public bool $prefix,
        public array $types = [],
        public int $limit = 1000,
    ) {}
}
