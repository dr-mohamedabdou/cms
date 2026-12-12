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
    public function table(string $name): Query;

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed;
}
