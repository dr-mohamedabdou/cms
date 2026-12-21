<?php

declare(strict_types=1);

namespace Cms\Search;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Whether the index can be trusted (ADR-034). It is "empty" after the
 * upgrade that added it, "building" while the first or a later full rebuild
 * runs (the cursor is the last item id done), and "ready" afterwards.
 * Visitors are served by the old title-and-excerpt match until the first
 * rebuild has finished; a later rebuild replaces documents in place, so
 * search keeps working while it runs.
 *
 * @internal
 */
final readonly class SearchState
{
    public const string EMPTY = 'empty';
    public const string BUILDING = 'building';
    public const string READY = 'ready';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * @return array{status: string, cursor: int, documents: int, started_at: ?\DateTimeImmutable, finished_at: ?\DateTimeImmutable, ever_ready: bool}
     */
    public function get(): array
    {
        $row = $this->db->table('search_state')->where('id', 1)->first() ?? [];
        $finished = Row::nullableString($row, 'finished_at');
        $started = Row::nullableString($row, 'started_at');

        return [
            'status' => $row === [] ? self::EMPTY : Row::string($row, 'status'),
            'cursor' => $row === [] ? 0 : Row::int($row, 'cursor'),
            'documents' => $row === [] ? 0 : Row::int($row, 'documents'),
            'started_at' => $started === null ? null : new \DateTimeImmutable($started, new \DateTimeZone('UTC')),
            'finished_at' => $finished === null ? null : new \DateTimeImmutable($finished, new \DateTimeZone('UTC')),
            'ever_ready' => $finished !== null,
        ];
    }

    /** True once a full build has finished at least once. */
    public function usable(): bool
    {
        return $this->get()['ever_ready'];
    }

    public function start(): void
    {
        $this->write(['status' => self::BUILDING, 'cursor' => 0, 'documents' => 0, 'started_at' => $this->now()]);
    }

    public function progress(int $cursor, int $documents): void
    {
        $this->write(['cursor' => $cursor, 'documents' => $documents]);
    }

    public function finish(int $documents): void
    {
        $this->write(['status' => self::READY, 'documents' => $documents, 'finished_at' => $this->now()]);
    }

    /**
     * @param array<string, scalar|null> $values
     */
    private function write(array $values): void
    {
        if ($this->db->table('search_state')->where('id', 1)->exists()) {
            $this->db->table('search_state')->where('id', 1)->update($values);
        } else {
            $this->db->table('search_state')->insert($values + ['id' => 1, 'status' => self::EMPTY, 'cursor' => 0, 'documents' => 0]);
        }
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
