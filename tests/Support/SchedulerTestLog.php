<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

/** @internal */
final class SchedulerTestLog
{
    /** @var list<string> */
    public array $entries = [];
    public int $failuresLeft = 0;
}
