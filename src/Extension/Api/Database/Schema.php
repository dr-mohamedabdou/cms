<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * Schema changes on the plugin's own tables only. Table names are plain
 * lowercase identifiers without prefix.
 *
 * @api
 */
interface Schema
{
    /**
     * Creates a plugin table; the callback defines its columns on a Table.
     *
     * @param callable(Table): void $definition
     */
    public function create(string $table, callable $definition): void;

    /**
     * Changes a plugin table; the callback adds or drops columns on a Table.
     *
     * @param callable(Table): void $definition
     */
    public function alter(string $table, callable $definition): void;

    /** Drops a plugin table if it exists. */
    public function drop(string $table): void;

    /** Whether the plugin table exists. */
    public function hasTable(string $table): bool;
}
