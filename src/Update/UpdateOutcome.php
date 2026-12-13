<?php

declare(strict_types=1);

namespace Cms\Update;

/**
 * What apply(), finish() or a rollback ended with.
 *
 * @internal
 */
final readonly class UpdateOutcome
{
    /**
     * @param string $status one of UpdateRecord's statuses
     * @param list<string> $log
     */
    public function __construct(
        public string $uuid,
        public string $status,
        public string $from,
        public string $to,
        public array $log,
    ) {}
}
