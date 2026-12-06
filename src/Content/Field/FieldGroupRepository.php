<?php

declare(strict_types=1);

namespace Cms\Content\Field;

use Cms\Content\Json;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Storage for field groups and their field definitions, cached for the process.
 *
 * @internal
 */
final class FieldGroupRepository
{
    /** @var array<string, FieldGroup>|null */
    private ?array $cache = null;

    public function __construct(private readonly Connection $db) {}

    /**
     * @return array<string, FieldGroup> key => group, in display order
     */
    public function all(): array
    {
        if ($this->cache === null) {
            $fields = [];
            foreach ($this->db->table('field_definitions')->orderBy('sort')->orderBy('id')->get() as $row) {
                try {
                    $fields[Row::int($row, 'field_group_id')][] = new FieldDefinition(
                        Row::string($row, 'key'),
                        Row::string($row, 'type'),
                        Json::texts($row['label'] ?? null),
                        Json::texts($row['help'] ?? null),
                        self::config($row['config'] ?? null),
                        Row::bool($row, 'is_required'),
                        Row::bool($row, 'is_translatable'),
                        Row::bool($row, 'is_indexed'),
                    );
                } catch (\InvalidArgumentException) {
                    continue; // a hand-edited row with a bad key is ignored rather than breaking every screen
                }
            }
            $this->cache = [];
            foreach ($this->db->table('field_groups')->orderBy('sort')->orderBy('id')->get() as $row) {
                $group = FieldGroup::fromRow($row, $fields[Row::int($row, 'id')] ?? []);
                $this->cache[$group->key] = $group;
            }
        }

        return $this->cache;
    }

    public function find(string $key): ?FieldGroup
    {
        return $this->all()[$key] ?? null;
    }

    /**
     * @return list<FieldGroup>
     */
    public function forType(string $contentType): array
    {
        return array_values(array_filter($this->all(), static fn(FieldGroup $g): bool => $g->appliesTo($contentType)));
    }

    /**
     * Every field of the groups that apply to the type. A key used by two
     * groups belongs to the first.
     *
     * @return list<FieldDefinition>
     */
    public function fieldsFor(string $contentType): array
    {
        $fields = [];
        foreach ($this->forType($contentType) as $group) {
            foreach ($group->fields as $field) {
                $fields[$field->key] ??= $field;
            }
        }

        return array_values($fields);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertGroup(array $values): int
    {
        $this->cache = null;

        return $this->db->table('field_groups')->insertGetId($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updateGroup(int $id, array $values): void
    {
        $this->db->table('field_groups')->where('id', $id)->update($values);
        $this->cache = null;
    }

    public function deleteGroup(int $id): void
    {
        $this->db->table('field_groups')->where('id', $id)->delete();
        $this->cache = null;
    }

    /**
     * Replaces the fields of a group.
     *
     * @param list<array<string, mixed>> $rows
     */
    public function replaceFields(int $groupId, array $rows): void
    {
        $this->db->table('field_definitions')->where('field_group_id', $groupId)->delete();
        foreach ($rows as $row) {
            $this->db->table('field_definitions')->insert(['field_group_id' => $groupId] + $row);
        }
        $this->cache = null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function config(mixed $json): array
    {
        $config = [];
        foreach (Json::decodeArray($json) as $key => $value) {
            if (is_string($key)) {
                $config[$key] = $value;
            }
        }

        return $config;
    }
}
