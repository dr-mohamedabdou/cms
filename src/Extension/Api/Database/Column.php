<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * A column being defined in a migration; its methods can be chained.
 *
 * @api
 */
interface Column
{
    /** Allows NULL values. */
    public function nullable(bool $nullable = true): self;

    /** Sets the default value. */
    public function default(string|int|float|bool|null $value): self;

    /** Makes a numeric column unsigned. */
    public function unsigned(): self;
}
