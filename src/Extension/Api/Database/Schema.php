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
     * @param callable(Table): void $definition
     */
    public function create(string $table, callable $definition): void;

    /**
     * @param callable(Table): void $definition
     */
    public function alter(string $table, callable $definition): void;

    public function drop(string $table): void;

    public function hasTable(string $table): bool;
}
