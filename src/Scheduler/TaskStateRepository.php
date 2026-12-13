<?php

declare(strict_types=1);

namespace Cms\Scheduler;

use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * @internal
 */
final readonly class TaskStateRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @return array<string, TaskState> by name
     */
    public function all(): array
    {
        $states = [];
        foreach ($this->db->table('scheduled_tasks')->orderBy('name')->get() as $row) {
            $state = self::hydrate($row);
            $states[$state->name] = $state;
        }

        return $states;
    }

    public function find(string $name): ?TaskState
    {
        $row = $this->db->table('scheduled_tasks')->where('name', $name)->first();

        return $row === null ? null : self::hydrate($row);
    }

    public function started(string $name, \DateTimeImmutable $now): void
    {
        if ($this->db->table('scheduled_tasks')->where('name', $name)->update(['last_started_at' => $now, 'last_status' => 'running']) === 0
            && !$this->db->table('scheduled_tasks')->where('name', $name)->exists()) {
            $this->db->table('scheduled_tasks')->insert(['name' => $name, 'last_started_at' => $now, 'last_status' => 'running']);
        }
    }

    public function finished(string $name, \DateTimeImmutable $now, \DateTimeImmutable $next, ?string $summary, ?string $error): void
    {
        $this->db->statement(
            'UPDATE ' . $this->db->quoteTable('scheduled_tasks') . ' SET last_finished_at = ?, next_run_at = ?, last_status = ?, last_summary = ?, last_error = ?,'
            . ' run_count = run_count + 1, failure_count = failure_count + ? WHERE name = ?',
            [$now, $next, $error === null ? 'succeeded' : 'failed', $summary === null ? null : mb_substr($summary, 0, 255), $error === null ? null : mb_substr($error, 0, 4000), $error === null ? 0 : 1, $name],
        );
    }

    /** Makes a task due now (the "Run now" action). */
    public function dueNow(string $name, \DateTimeImmutable $now): void
    {
        if ($this->db->table('scheduled_tasks')->where('name', $name)->update(['next_run_at' => $now]) === 0
            && !$this->db->table('scheduled_tasks')->where('name', $name)->exists()) {
            $this->db->table('scheduled_tasks')->insert(['name' => $name, 'next_run_at' => $now]);
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): TaskState
    {
        return new TaskState(
            Row::string($row, 'name'),
            self::date($row['next_run_at'] ?? null),
            self::date($row['last_started_at'] ?? null),
            self::date($row['last_finished_at'] ?? null),
            Row::nullableString($row, 'last_status'),
            Row::nullableString($row, 'last_summary'),
            Row::nullableString($row, 'last_error'),
            Row::int($row, 'run_count'),
            Row::int($row, 'failure_count'),
        );
    }

    private static function date(mixed $value): ?\DateTimeImmutable
    {
        return is_string($value) ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }
}
