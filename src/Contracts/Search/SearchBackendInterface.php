<?php

declare(strict_types=1);

namespace Cms\Contracts\Search;

/**
 * A search engine (ADR-034). The core keeps its own database index and
 * decides what a visitor may see: a backend only ranks. A plugin adds one
 * with PluginRegistrar::searchBackend() (capability search.backend);
 * administrators choose it in System → Search. When a backend throws, the
 * core falls back to its database index and logs the failure.
 *
 * Plugin backends are told about changes from the job queue, after the
 * content change was committed, so index() and remove() may call out to a
 * service. They must be idempotent.
 */
interface SearchBackendInterface
{
    /** Lower-case letters, digits and "_", unique among backends. */
    public function key(): string;

    /**
     * The backend's name, by locale.
     *
     * @return array<string, string> locale => name shown to administrators
     */
    public function label(): array;

    /** Adds or replaces a document. */
    public function index(SearchDocument $document): void;

    /** Removes an item's document, by UUID. */
    public function remove(string $uuid): void;

    /** Removes every document, before a full rebuild. */
    public function clear(): void;

    /**
     * UUIDs of matching items, best first, at most $query->limit. Items need
     * not be live or public: the core filters them.
     *
     * @return list<string>
     */
    public function search(SearchQuery $query): array;
}
