<?php

declare(strict_types=1);

namespace Cms\Contracts\Search;

/**
 * What a search backend indexes for one content item (ADR-034): the text
 * of its live revision, as plain text, and the same text already through
 * the core's pipeline as weighted terms (Arabic letter variants unified,
 * diacritics and case removed, definite-article stems added). A backend
 * may index either. One document per item; indexing it again replaces it.
 */
final readonly class SearchDocument
{
    /**
     * @param array<string, int> $terms normalised term => weight (title 5, excerpt 3, body 1, summed)
     */
    public function __construct(
        public string $uuid,
        public string $language,
        public string $type,
        public string $title,
        public string $excerpt,
        public string $body,
        public array $terms,
        public \DateTimeImmutable $date,
    ) {}
}
