<?php

declare(strict_types=1);

namespace Cms\Scheduler\Job;

/**
 * Runs one type of job. Handlers run as the system actor: whoever queued
 * the job was authorized when it was queued.
 *
 * @internal
 */
interface JobHandlerInterface
{
    /**
     * @param array<string, mixed> $payload
     *
     * @return string|null a short result shown in the admin
     *
     * @throws \Throwable on failure; the job is retried while attempts remain
     */
    public function handle(array $payload, Job $job): ?string;
}
