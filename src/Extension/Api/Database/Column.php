<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Database;

/**
 * @api
 */
interface Column
{
    public function nullable(bool $nullable = true): self;

    public function default(string|int|float|bool|null $value): self;

    public function unsigned(): self;
}
