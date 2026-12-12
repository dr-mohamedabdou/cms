<?php

declare(strict_types=1);

namespace Cms\Extension\Lifecycle;

use Cms\Database\Schema\ColumnDefinition;
use Cms\Extension\Api\Database\Column;

/**
 * @internal
 */
final readonly class PluginColumn implements Column
{
    public function __construct(private ColumnDefinition $column) {}

    public function nullable(bool $nullable = true): Column
    {
        $this->column->nullable($nullable);

        return $this;
    }

    public function default(string|int|float|bool|null $value): Column
    {
        $this->column->default($value);

        return $this;
    }

    public function unsigned(): Column
    {
        $this->column->unsigned();

        return $this;
    }
}
