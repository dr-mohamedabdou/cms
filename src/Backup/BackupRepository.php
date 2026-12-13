<?php

declare(strict_types=1);

namespace Cms\Backup;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * @internal
 */
final readonly class BackupRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): void
    {
        $this->db->table('backups')->insert($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table('backups')->where('id', $id)->update($values);
    }

    public function delete(int $id): void
    {
        $this->db->table('backups')->where('id', $id)->delete();
    }

    public function find(string $uuid): ?Backup
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('backups')->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<Backup> newest first
     */
    public function all(int $limit = 200): array
    {
        return array_map(self::hydrate(...), $this->db->table('backups')->orderBy('started_at', 'desc')->orderBy('id', 'desc')->limit($limit)->get());
    }

    public function latestSucceeded(?string $trigger = null): ?Backup
    {
        $query = $this->db->table('backups')->where('status', Backup::SUCCEEDED)->orderBy('started_at', 'desc')->orderBy('id', 'desc');
        if ($trigger !== null) {
            $query->where('trigger', $trigger);
        }
        $row = $query->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Backup
    {
        $utc = new \DateTimeZone('UTC');
        $finished = Row::nullableString($row, 'finished_at');

        return new Backup(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'type'),
            Row::string($row, 'trigger'),
            Row::string($row, 'status'),
            Row::string($row, 'location'),
            Row::int($row, 'size'),
            Row::nullableString($row, 'checksum_sha256'),
            Row::bool($row, 'encrypted'),
            Row::bool($row, 'includes_config'),
            Row::string($row, 'core_version'),
            Row::nullableString($row, 'note'),
            new \DateTimeImmutable(Row::string($row, 'started_at'), $utc),
            $finished === null ? null : new \DateTimeImmutable($finished, $utc),
            Row::nullableString($row, 'error'),
            Row::nullableInt($row, 'created_by'),
        );
    }
}
