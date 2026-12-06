<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Storage for roles, permissions and their links.
 *
 * @internal
 */
final readonly class RoleRepository
{
    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * System roles first (in their defined order), then custom roles by slug.
     *
     * @return list<Role>
     */
    public function all(): array
    {
        $grants = [];
        foreach ($this->db->select(
            'SELECT rp.role_id, p.`key` FROM ' . $this->db->quoteTable('role_permissions') . ' rp JOIN ' . $this->db->quoteTable('permissions') . ' p ON p.id = rp.permission_id ORDER BY p.`key`',
        ) as $row) {
            $grants[Row::int($row, 'role_id')][] = Row::string($row, 'key');
        }
        $counts = [];
        foreach ($this->db->select(
            'SELECT ur.role_id, COUNT(*) AS n FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('users') . ' u ON u.id = ur.user_id WHERE u.deleted_at IS NULL GROUP BY ur.role_id',
        ) as $row) {
            $counts[Row::int($row, 'role_id')] = Row::int($row, 'n');
        }

        $roles = [];
        foreach ($this->db->table('roles')->orderBy('slug')->get() as $row) {
            $id = Row::int($row, 'id');
            $roles[] = new Role(
                Row::string($row, 'slug'),
                self::texts($row['name'] ?? null),
                self::texts($row['description'] ?? null),
                Row::bool($row, 'is_system'),
                Row::bool($row, 'requires_2fa'),
                $grants[$id] ?? [],
                $counts[$id] ?? 0,
            );
        }
        $order = array_flip(array_keys(SystemRoles::definitions()));
        usort($roles, static fn(Role $a, Role $b): int => [$order[$a->slug] ?? PHP_INT_MAX, $a->slug] <=> [$order[$b->slug] ?? PHP_INT_MAX, $b->slug]);

        return $roles;
    }

    public function find(string $slug): ?Role
    {
        foreach ($this->all() as $role) {
            if ($role->slug === $slug) {
                return $role;
            }
        }

        return null;
    }

    /**
     * Every registered permission, ordered by key.
     *
     * @return list<array{key: string, description: array<string, string>, source: string, dangerous: bool}>
     */
    public function permissions(): array
    {
        return array_map(static fn(array $row): array => [
            'key' => Row::string($row, 'key'),
            'description' => self::texts($row['description'] ?? null),
            'source' => Row::string($row, 'source'),
            'dangerous' => Row::bool($row, 'is_dangerous'),
        ], $this->db->table('permissions')->orderBy('key')->get());
    }

    /**
     * @param array<string, string> $name
     * @param array<string, string> $description
     * @param list<string> $permissions
     */
    public function create(string $slug, array $name, array $description, bool $requiresTwoFactor, array $permissions): void
    {
        $now = $this->clock->now();
        $this->db->transaction(function (Connection $db) use ($slug, $name, $description, $requiresTwoFactor, $permissions, $now): void {
            $id = $db->table('roles')->insertGetId([
                'slug' => $slug,
                'name' => self::json($name),
                'description' => self::json($description),
                'is_system' => false,
                'requires_2fa' => $requiresTwoFactor,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->grant($db, $id, $permissions);
        });
    }

    /**
     * @param array<string, string>|null $name null keeps the stored name
     * @param array<string, string>|null $description null keeps the stored description
     * @param list<string> $permissions
     */
    public function update(string $slug, ?array $name, ?array $description, bool $requiresTwoFactor, array $permissions): void
    {
        $this->db->transaction(function (Connection $db) use ($slug, $name, $description, $requiresTwoFactor, $permissions): void {
            $id = Row::scalarInt($db->table('roles')->where('slug', $slug)->lockForUpdate()->value('id'));
            $values = ['requires_2fa' => $requiresTwoFactor, 'updated_at' => $this->clock->now()];
            if ($name !== null) {
                $values['name'] = self::json($name);
            }
            if ($description !== null) {
                $values['description'] = self::json($description);
            }
            $db->table('roles')->where('id', $id)->update($values);
            $db->table('role_permissions')->where('role_id', $id)->delete();
            $this->grant($db, $id, $permissions);
        });
    }

    public function delete(string $slug): void
    {
        $this->db->table('roles')->where('slug', $slug)->where('is_system', false)->delete();
    }

    /**
     * @param list<string> $permissions
     */
    private function grant(Connection $db, int $roleId, array $permissions): void
    {
        if ($permissions === []) {
            return;
        }
        foreach ($db->table('permissions')->select('id')->whereIn('key', $permissions)->get() as $row) {
            $db->table('role_permissions')->insert(['role_id' => $roleId, 'permission_id' => Row::int($row, 'id')]);
        }
    }

    /**
     * @param array<string, string> $texts
     */
    private static function json(array $texts): string
    {
        return json_encode($texts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_FORCE_OBJECT);
    }

    /**
     * @return array<string, string>
     */
    private static function texts(mixed $json): array
    {
        $decoded = is_string($json) ? json_decode($json, true) : null;
        $texts = [];
        foreach (is_array($decoded) ? $decoded : [] as $code => $text) {
            if (is_string($code) && is_string($text)) {
                $texts[$code] = $text;
            }
        }

        return $texts;
    }
}
