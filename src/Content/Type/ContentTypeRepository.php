<?php

declare(strict_types=1);

namespace Cms\Content\Type;

use Cms\Database\Connection;

/**
 * Storage for content types, cached for the process.
 *
 * @internal
 */
final class ContentTypeRepository
{
    public const string TABLE = 'content_types';

    /** @var array<string, ContentType>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array<string, ContentType> key => type, system types first
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            foreach ($this->db->table(self::TABLE)->orderBy('is_system', 'desc')->orderBy('id')->get() as $row) {
                $type = ContentType::fromRow($row);
                $this->cache[$type->key] = $type;
            }
        }

        return $this->cache;
    }

    public function find(string $key): ?ContentType
    {
        return $this->all()[$key] ?? null;
    }

    public function findById(int $id): ?ContentType
    {
        foreach ($this->all() as $type) {
            if ($type->id === $id) {
                return $type;
            }
        }

        return null;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        $this->cache = null;

        return $this->db->table(self::TABLE)->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->update($values);
        $this->cache = null;
    }

    public function delete(int $id): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->delete();
        $this->cache = null;
    }

    public function hasItems(int $id): bool
    {
        return $this->db->table('content_items')->where('content_type_id', $id)->exists();
    }
}
