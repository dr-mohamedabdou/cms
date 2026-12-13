<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Foundation\Paths;

/**
 * One scheduler run at a time, through an exclusive flock() on a file in
 * storage/locks, and the heartbeat that tells whether cron is running. Both
 * are files, so checking the heartbeat on a web request needs no database
 * query. Assumes one web server (ADR-030).
 *
 * @internal
 */
final class SchedulerLock
{
    /** @var resource|null */
    private $handle = null;

    public function __construct(private readonly Paths $paths) {}

    public function acquire(): bool
    {
        if ($this->handle !== null) {
            return true;
        }
        $directory = $this->paths->storage('locks');
        if (!is_dir($directory) && !@mkdir($directory, 0o775, true) && !is_dir($directory)) {
            return false;
        }
        $handle = @fopen($directory . '/scheduler.lock', 'c');
        if ($handle === false) {
            return false;
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);

            return false;
        }
        $this->handle = $handle;

        return true;
    }

    public function release(): void
    {
        if ($this->handle !== null) {
            flock($this->handle, LOCK_UN);
            fclose($this->handle);
            $this->handle = null;
        }
    }

    public function beat(\DateTimeImmutable $now, string $trigger): void
    {
        $directory = $this->paths->storage('locks');
        if (!is_dir($directory)) {
            @mkdir($directory, 0o775, true);
        }
        @file_put_contents($directory . '/scheduler.heartbeat', json_encode(['at' => $now->format(DATE_ATOM), 'trigger' => $trigger], JSON_THROW_ON_ERROR), LOCK_EX);
    }

    /**
     * The last run: when, and whether cron or the pseudo-cron started it.
     *
     * @return array{at: \DateTimeImmutable, trigger: string}|null
     */
    public function heartbeat(): ?array
    {
        $file = $this->paths->storage('locks/scheduler.heartbeat');
        $data = is_file($file) ? json_decode((string) @file_get_contents($file), true) : null;
        if (!is_array($data) || !is_string($data['at'] ?? null) || !is_string($data['trigger'] ?? null)) {
            return null;
        }
        try {
            return ['at' => new \DateTimeImmutable($data['at']), 'trigger' => $data['trigger']];
        } catch (\Exception) {
            return null;
        }
    }

    public function __destruct()
    {
        $this->release();
    }
}
