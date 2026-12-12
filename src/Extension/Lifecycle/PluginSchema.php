<?php

declare(strict_types=1);

namespace Cms\Extension\Lifecycle;

use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema as CoreSchema;
use Cms\Extension\Api\Database\Schema;
use Cms\Extension\Api\Database\Table;
use Cms\Extension\Runtime\Services\PluginTables;

/**
 * The plugin API's schema: every table name is turned into the plugin's
 * prefixed name, so a migration cannot create, alter or drop core tables.
 *
 * @internal
 */
final readonly class PluginSchema implements Schema
{
    public function __construct(private string $slug, private CoreSchema $schema) {}

    public function create(string $table, callable $definition): void
    {
        $this->schema->create(PluginTables::name($this->slug, $table), static function (Blueprint $blueprint) use ($definition): void {
            $definition(new PluginTable($blueprint));
        });
    }

    public function alter(string $table, callable $definition): void
    {
        $this->schema->table(PluginTables::name($this->slug, $table), static function (Blueprint $blueprint) use ($definition): void {
            $definition(new PluginTable($blueprint));
        });
    }

    public function drop(string $table): void
    {
        $this->schema->dropIfExists(PluginTables::name($this->slug, $table));
    }

    public function hasTable(string $table): bool
    {
        return $this->schema->hasTable(PluginTables::name($this->slug, $table));
    }
}
