<?php

declare(strict_types=1);

namespace Cms\Scheduler\Job;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * The jobs table (ADR-030). Jobs are reserved one at a time; the scheduler
 * lock means only one worker runs, and the conditional update keeps a
 * reservation safe even if that ever changes.
 *
 * @internal
 */
final readonly class JobQueue
{
    public const string TYPE = '/^[a-z0-9][a-z0-9_.-]{0,119}$/D';
    /** A running job older than this is considered abandoned (the process died). */
    public const int STALE_AFTER_SECONDS = 900;

    public function __construct(private Connection $db, private ClockInterface $clock, private IdGenerator $ids) {}

    /**
     * @param array<string, mixed> $payload
     */
    public function push(string $type, array $payload = [], int $maxAttempts = 3, int $delaySeconds = 0, ?int $createdBy = null): Job
    {
        if (preg_match(self::TYPE, $type) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid job type "%s".', $type));
        }
        $now = $this->clock->now();
        $uuid = $this->ids->uuid();
        $this->db->table('jobs')->insert([
            'uuid' => IdGenerator::uuidToBytes($uuid),
            'type' => $type,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'status' => Job::QUEUED,
            'attempts' => 0,
            'max_attempts' => max(1, min(10, $maxAttempts)),
            'available_at' => $now->modify('+' . max(0, $delaySeconds) . ' seconds'),
            'created_by' => $createdBy,
            'created_at' => $now,
        ]);

        return $this->find($uuid) ?? throw new \LogicException('The job was not stored.');
    }

    public function find(string $uuid): ?Job
    {
        $row = $this->db->table('jobs')->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<Job> newest first
     */
    public function recent(int $limit = 50, ?string $type = null): array
    {
        $query = $this->db->table('jobs')->orderBy('id', 'desc')->limit($limit);
        if ($type !== null) {
            $query->where('type', $type);
        }

        return array_map(self::hydrate(...), $query->get());
    }

    /** Whether a job of this type is queued or running. */
    public function hasPending(string $type): bool
    {
        return $this->db->table('jobs')->where('type', $type)->whereIn('status', [Job::QUEUED, Job::RUNNING])->exists();
    }

    /** The next job that is due, marked running; null when there is none. */
    public function reserve(): ?Job
    {
        $now = $this->clock->now();
        $this->releaseStale($now);
        for ($tries = 0; $tries < 5; $tries++) {
            $row = $this->db->table('jobs')->where('status', Job::QUEUED)->where('available_at', '<=', $now)->orderBy('available_at')->orderBy('id')->first();
            if ($row === null) {
                return null;
            }
            $id = Row::int($row, 'id');
            $taken = $this->db->statement(
                'UPDATE ' . $this->db->quoteTable('jobs') . ' SET status = ?, reserved_at = ?, attempts = attempts + 1 WHERE id = ? AND status = ?',
                [Job::RUNNING, $now, $id, Job::QUEUED],
            );
            if ($taken === 1) {
                $reserved = $this->db->table('jobs')->where('id', $id)->first();

                return $reserved === null ? null : self::hydrate($reserved);
            }
        }

        return null;
    }

    public function succeeded(Job $job, ?string $result): void
    {
        $this->db->table('jobs')->where('id', $job->id)->update([
            'status' => Job::SUCCEEDED,
            'finished_at' => $this->clock->now(),
            'result' => $result === null ? null : mb_substr($result, 0, 255),
            'last_error' => null,
        ]);
    }

    /** Retries with backoff (1, 2, 4… minutes) while attempts remain, otherwise fails the job. */
    public function failed(Job $job, string $error): void
    {
        $now = $this->clock->now();
        $retry = $job->attempts < $job->maxAttempts;
        $this->db->table('jobs')->where('id', $job->id)->update([
            'status' => $retry ? Job::QUEUED : Job::FAILED,
            'available_at' => $retry ? $now->modify('+' . (60 * 2 ** max(0, $job->attempts - 1)) . ' seconds') : $job->availableAt,
            'reserved_at' => null,
            'finished_at' => $retry ? null : $now,
            'last_error' => mb_substr($error, 0, 4000),
        ]);
    }

    /** Deletes finished jobs older than the given date. */
    public function prune(\DateTimeImmutable $before): int
    {
        return $this->db->table('jobs')->whereIn('status', [Job::SUCCEEDED, Job::FAILED])->where('finished_at', '<', $before)->delete();
    }

    private function releaseStale(\DateTimeImmutable $now): void
    {
        $limit = $now->modify('-' . self::STALE_AFTER_SECONDS . ' seconds');
        foreach ($this->db->table('jobs')->where('status', Job::RUNNING)->where('reserved_at', '<', $limit)->get() as $row) {
            $this->failed(self::hydrate($row), 'The job was abandoned (the process stopped before it finished).');
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Job
    {
        $decoded = json_decode(Row::string($row, 'payload'), true);
        $payload = [];
        foreach (is_array($decoded) ? $decoded : [] as $key => $value) {
            $payload[(string) $key] = $value;
        }
        $utc = new \DateTimeZone('UTC');
        $finished = Row::nullableString($row, 'finished_at');

        return new Job(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'type'),
            $payload,
            Row::string($row, 'status'),
            Row::int($row, 'attempts'),
            Row::int($row, 'max_attempts'),
            new \DateTimeImmutable(Row::string($row, 'available_at'), $utc),
            $finished === null ? null : new \DateTimeImmutable($finished, $utc),
            Row::nullableString($row, 'result'),
            Row::nullableString($row, 'last_error'),
            Row::nullableInt($row, 'created_by'),
            new \DateTimeImmutable(Row::string($row, 'created_at'), $utc),
        );
    }
}
