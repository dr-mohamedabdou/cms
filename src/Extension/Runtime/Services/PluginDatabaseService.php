<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Database\Connection;
use Cms\Extension\Api\Database\PluginDatabase;
use Cms\Extension\Api\Database\Query;
use Cms\Foundation\Application;

/**
 * @internal
 */
final readonly class PluginDatabaseService implements PluginDatabase
{
    public function __construct(private string $slug, private Application $app) {}

    public function table(string $name): Query
    {
        $connection = $this->app->make(Connection::class);

        return new PluginQuery($connection->table(PluginTables::name($this->slug, $name)));
    }

    public function transaction(callable $callback): mixed
    {
        return $this->app->make(Connection::class)->transaction($callback);
    }
}
