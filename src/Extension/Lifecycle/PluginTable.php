<?php

declare(strict_types=1);

namespace Cms\Extension\Lifecycle;

use Cms\Database\Schema\Blueprint;
use Cms\Extension\Api\Database\Column;
use Cms\Extension\Api\Database\Table;

/**
 * @internal
 */
final readonly class PluginTable implements Table
{
    public function __construct(private Blueprint $blueprint) {}

    public function id(string $name = 'id'): Column
    {
        return new PluginColumn($this->blueprint->id($name));
    }

    public function uuid(string $name = 'uuid'): Column
    {
        // Plugins handle UUIDs as strings, so they are stored as text, not packed like the core's.
        return new PluginColumn($this->blueprint->char($name, 36));
    }

    public function string(string $name, int $length = 191): Column
    {
        return new PluginColumn($this->blueprint->string($name, $length));
    }

    public function text(string $name): Column
    {
        return new PluginColumn($this->blueprint->text($name));
    }

    public function integer(string $name): Column
    {
        return new PluginColumn($this->blueprint->integer($name));
    }

    public function bigInteger(string $name): Column
    {
        return new PluginColumn($this->blueprint->bigInteger($name));
    }

    public function boolean(string $name): Column
    {
        return new PluginColumn($this->blueprint->boolean($name));
    }

    public function decimal(string $name, int $precision = 20, int $scale = 6): Column
    {
        return new PluginColumn($this->blueprint->decimal($name, $precision, $scale));
    }

    public function dateTime(string $name): Column
    {
        return new PluginColumn($this->blueprint->dateTime($name));
    }

    public function date(string $name): Column
    {
        return new PluginColumn($this->blueprint->date($name));
    }

    public function json(string $name): Column
    {
        return new PluginColumn($this->blueprint->json($name));
    }

    public function timestamps(): void
    {
        $this->blueprint->timestamps();
    }

    public function index(array $columns): void
    {
        $this->blueprint->index($columns);
    }

    public function unique(array $columns): void
    {
        $this->blueprint->unique($columns);
    }

    public function dropColumn(string $name): void
    {
        $this->blueprint->dropColumn($name);
    }
}
