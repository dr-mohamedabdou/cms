<?php

declare(strict_types=1);

namespace Cms\Extension;

use Cms\Database\Connection;

/**
 * @internal
 */
final readonly class ExtensionRepository
{
    public function __construct(private Connection $db) {}

    public function find(string $type, string $slug): ?ExtensionRecord
    {
        $row = $this->db->table('extensions')->where('type', $type)->where('slug', $slug)->first();

        return $row === null ? null : ExtensionRecord::fromRow($row);
    }

    /**
     * @return array<string, ExtensionRecord> by slug
     */
    public function all(string $type): array
    {
        $records = [];
        foreach ($this->db->table('extensions')->where('type', $type)->orderBy('slug')->get() as $row) {
            $record = ExtensionRecord::fromRow($row);
            $records[$record->slug] = $record;
        }

        return $records;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): void
    {
        $this->db->table('extensions')->insert($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table('extensions')->where('id', $id)->update($values);
    }

    /**
     * Keys of the permissions recorded with a source ("plugin:{slug}").
     *
     * @return list<string>
     */
    public function permissionKeys(string $source): array
    {
        return array_values(array_filter(
            array_map(static fn(array $row): mixed => $row['key'] ?? null, $this->db->table('permissions')->select('key')->where('source', $source)->get()),
            is_string(...),
        ));
    }

    public function delete(int $id): void
    {
        $this->db->table('extensions')->where('id', $id)->delete();
    }
}
