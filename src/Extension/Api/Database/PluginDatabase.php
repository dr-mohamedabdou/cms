<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * The plugin's own tables. Names are given without prefix; "notes" is the
 * table {prefix}p_{slug}_notes. Core tables cannot be reached through this API.
 *
 * @api
 */
interface PluginDatabase
{
    /** A query on one of the plugin's tables, by its name without the prefix. */
    public function table(string $name): Query;

    /**
     * Runs the callback in a transaction and returns its result; an exception rolls it back.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed;
}
