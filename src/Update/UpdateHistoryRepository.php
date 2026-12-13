<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * @internal
 */
final readonly class UpdateHistoryRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): void
    {
        $this->db->table('update_history')->insert($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(string $uuid, array $values): void
    {
        $this->db->table('update_history')->where('uuid', IdGenerator::uuidToBytes($uuid))->update($values);
    }

    public function find(string $uuid): ?UpdateRecord
    {
        $row = $this->db->table('update_history')->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : self::hydrate($row);
    }

    /**
     * @return list<UpdateRecord> newest first
     */
    public function all(int $limit = 50): array
    {
        return array_map(self::hydrate(...), $this->db->table('update_history')->orderBy('started_at', 'desc')->orderBy('id', 'desc')->limit($limit)->get());
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): UpdateRecord
    {
        $utc = new \DateTimeZone('UTC');
        $finished = Row::nullableString($row, 'finished_at');
        $backup = Row::nullableString($row, 'backup_uuid');

        return new UpdateRecord(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'component'),
            Row::string($row, 'from_version'),
            Row::string($row, 'to_version'),
            Row::string($row, 'package_checksum'),
            Row::string($row, 'signature_key_id'),
            Row::string($row, 'status'),
            $backup === null ? null : IdGenerator::bytesToUuid($backup),
            Row::nullableString($row, 'log'),
            new \DateTimeImmutable(Row::string($row, 'started_at'), $utc),
            $finished === null ? null : new \DateTimeImmutable($finished, $utc),
        );
    }
}
