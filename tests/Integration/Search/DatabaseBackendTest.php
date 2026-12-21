<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Search;

use Cms\Contracts\Search\SearchBackendInterface;
use Cms\Search\DatabaseBackend;
use PHPUnit\Framework\Attributes\CoversNothing;

/**
 * The built-in index keeps the backend contract (ADR-034).
 */
#[CoversNothing]
final class DatabaseBackendTest extends SearchTestCase
{
    use SearchBackendContract;

    protected function contractBackend(): SearchBackendInterface
    {
        return $this->service(DatabaseBackend::class);
    }
}
