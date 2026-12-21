<?php

declare(strict_types=1);

namespace Cms\Auth\User;

use Cms\Auth\Rbac\SystemRoles;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * Data access for users and their roles. No authorization here: callers are
 * services that have already authorized.
 *
 * @internal
 */
final readonly class UserRepository
{
    public const string TABLE = 'users';

    public function __construct(private Connection $db, private IdGenerator $ids, private ClockInterface $clock) {}

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->table(self::TABLE)->where('email', self::normalizeEmail($email))->whereNull('deleted_at')->first();

        return $row === null ? null : User::fromRow($row);
    }

    public function findByUuid(string $uuid): ?User
    {
        try {
            $bytes = IdGenerator::uuidToBytes($uuid);
        } catch (\InvalidArgumentException) {
            return null;
        }
        $row = $this->db->table(self::TABLE)->where('uuid', $bytes)->whereNull('deleted_at')->first();

        return $row === null ? null : User::fromRow($row);
    }

    public function findById(int $id): ?User
    {
        $row = $this->db->table(self::TABLE)->where('id', $id)->whereNull('deleted_at')->first();

        return $row === null ? null : User::fromRow($row);
    }

    public function emailExists(string $email): bool
    {
        return $this->db->table(self::TABLE)->where('email', self::normalizeEmail($email))->exists();
    }

    /**
     * @return list<User>
     */
    public function all(): array
    {
        return array_map(User::fromRow(...), $this->db->table(self::TABLE)->whereNull('deleted_at')->orderBy('email')->get());
    }

    public function create(string $email, string $displayName, ?string $passwordHash, UserStatus $status, string $locale): User
    {
        $now = $this->now();
        $id = $this->db->table(self::TABLE)->insertGetId([
            'uuid' => $this->ids->uuidBytes(),
            'email' => self::normalizeEmail($email),
            'display_name' => $displayName,
            'password_hash' => $passwordHash,
            'status' => $status->value,
            'admin_locale' => $locale,
            'password_changed_at' => $passwordHash !== null ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        return $this->findById($id) ?? throw new \LogicException('The new user could not be read back.');
    }

    /**
     * @param array<string, scalar|null> $values
     */
    public function update(int $id, array $values): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->update($values + ['updated_at' => $this->now()]);
    }

    public function setPassword(int $id, string $hash): void
    {
        $this->update($id, ['password_hash' => $hash, 'password_changed_at' => $this->now()]);
    }

    /**
     * @return list<string> role slugs
     */
    public function roleSlugs(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT r.slug FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id WHERE ur.user_id = ? ORDER BY r.slug',
            [$userId],
        );

        return array_map(static fn(array $row): string => Row::string($row, 'slug'), $rows);
    }

    /**
     * @param list<string> $slugs
     */
    public function setRoles(int $userId, array $slugs): void
    {
        $ids = [];
        foreach ($slugs === [] ? [] : $this->db->table('roles')->whereIn('slug', $slugs)->select('id', 'slug')->get() as $row) {
            $ids[Row::string($row, 'slug')] = Row::int($row, 'id');
        }
        $missing = array_diff($slugs, array_keys($ids));
        if ($missing !== []) {
            throw new \InvalidArgumentException(sprintf('Unknown role(s): %s.', implode(', ', $missing)));
        }
        $this->db->transaction(function () use ($userId, $ids): void {
            $this->db->table('user_roles')->where('user_id', $userId)->delete();
            foreach ($ids as $roleId) {
                $this->db->table('user_roles')->insert(['user_id' => $userId, 'role_id' => $roleId]);
            }
        });
    }

    /**
     * @return list<string>
     */
    public function existingRoleSlugs(): array
    {
        return array_map(static fn(array $row): string => Row::string($row, 'slug'), $this->db->table('roles')->select('slug')->orderBy('slug')->get());
    }

    /**
     * @return list<string> permission keys granted through the user's roles
     */
    public function permissionKeys(int $userId): array
    {
        $rows = $this->db->select(
            'SELECT DISTINCT p.`key` FROM ' . $this->db->quoteTable('user_roles') . ' ur'
            . ' JOIN ' . $this->db->quoteTable('role_permissions') . ' rp ON rp.role_id = ur.role_id'
            . ' JOIN ' . $this->db->quoteTable('permissions') . ' p ON p.id = rp.permission_id'
            . ' WHERE ur.user_id = ?',
            [$userId],
        );

        return array_map(static fn(array $row): string => Row::string($row, 'key'), $rows);
    }

    /**
     * Whether a user holds a permission through a role, or is a super
     * administrator (who holds every permission).
     */
    public function holdsPermission(int $userId, string $permission): bool
    {
        return Row::scalarInt($this->db->scalar(
            'SELECT COUNT(*) FROM ' . $this->db->quoteTable('user_roles') . ' ur'
            . ' JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id'
            . ' LEFT JOIN ' . $this->db->quoteTable('role_permissions') . ' rp ON rp.role_id = r.id'
            . ' LEFT JOIN ' . $this->db->quoteTable('permissions') . ' p ON p.id = rp.permission_id'
            . ' WHERE ur.user_id = ? AND (r.slug = ? OR p.`key` = ?)',
            [$userId, SystemRoles::SUPER_ADMIN, $permission],
        )) > 0;
    }

    /**
     * Active users whose display name contains the text, by name.
     *
     * @return list<User>
     */
    public function activeByName(string $text, int $limit): array
    {
        $bindings = [UserStatus::Active->value];
        $where = 'u.status = ? AND u.deleted_at IS NULL';
        if ($text !== '') {
            $where .= ' AND u.display_name LIKE ?';
            $bindings[] = '%' . addcslashes($text, '%_\\') . '%';
        }
        $rows = $this->db->select(
            'SELECT u.* FROM ' . $this->db->quoteTable(self::TABLE) . ' u WHERE ' . $where . ' ORDER BY u.display_name, u.id LIMIT ' . max(1, min(500, $limit)),
            $bindings,
        );

        return array_map(User::fromRow(...), $rows);
    }

    public function requiresTwoFactor(int $userId): bool
    {
        return Row::scalarInt($this->db->scalar(
            'SELECT COUNT(*) FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id WHERE ur.user_id = ? AND r.requires_2fa = 1',
            [$userId],
        )) > 0;
    }

    public function countActiveSuperAdmins(): int
    {
        return Row::scalarInt($this->db->scalar(
            'SELECT COUNT(*) FROM ' . $this->db->quoteTable(self::TABLE) . ' u'
            . ' JOIN ' . $this->db->quoteTable('user_roles') . ' ur ON ur.user_id = u.id'
            . ' JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id'
            . " WHERE r.slug = ? AND u.status = 'active' AND u.deleted_at IS NULL",
            [SystemRoles::SUPER_ADMIN],
        ));
    }

    /**
     * IDs of active users who hold the permission, super administrators included.
     *
     * @return list<int>
     */
    public function idsHoldingPermission(string $permission): array
    {
        $rows = $this->db->select(
            'SELECT DISTINCT u.id FROM ' . $this->db->quoteTable(self::TABLE) . ' u'
            . ' JOIN ' . $this->db->quoteTable('user_roles') . ' ur ON ur.user_id = u.id'
            . ' JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id'
            . ' LEFT JOIN ' . $this->db->quoteTable('role_permissions') . ' rp ON rp.role_id = r.id'
            . ' LEFT JOIN ' . $this->db->quoteTable('permissions') . ' p ON p.id = rp.permission_id'
            . " WHERE u.status = 'active' AND u.deleted_at IS NULL AND (r.slug = ? OR p.`key` = ?)"
            . ' ORDER BY u.id',
            [SystemRoles::SUPER_ADMIN, $permission],
        );

        return array_map(static fn(array $row): int => Row::int($row, 'id'), $rows);
    }

    /**
     * One page of users, newest first, filtered by a search term (email or
     * name), a status and a role.
     *
     * @return array{users: list<User>, total: int}
     */
    public function search(string $term, ?UserStatus $status, ?string $role, int $limit, int $offset): array
    {
        $where = ['u.deleted_at IS NULL'];
        $bindings = [];
        if ($term !== '') {
            $like = '%' . addcslashes($term, '%_\\') . '%';
            $where[] = '(u.email LIKE ? OR u.display_name LIKE ?)';
            array_push($bindings, $like, $like);
        }
        if ($status !== null) {
            $where[] = 'u.status = ?';
            $bindings[] = $status->value;
        }
        if ($role !== null) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id WHERE ur.user_id = u.id AND r.slug = ?)';
            $bindings[] = $role;
        }
        $from = ' FROM ' . $this->db->quoteTable(self::TABLE) . ' u WHERE ' . implode(' AND ', $where);
        $total = Row::scalarInt($this->db->scalar('SELECT COUNT(*)' . $from, $bindings));
        $rows = $this->db->select('SELECT u.*' . $from . ' ORDER BY u.id DESC LIMIT ' . max(1, $limit) . ' OFFSET ' . max(0, $offset), $bindings);

        return ['users' => array_map(User::fromRow(...), $rows), 'total' => $total];
    }

    /**
     * @param list<int> $userIds
     *
     * @return array<int, list<string>> user ID => role slugs
     */
    public function roleSlugsFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }
        $rows = $this->db->select(
            'SELECT ur.user_id, r.slug FROM ' . $this->db->quoteTable('user_roles') . ' ur JOIN ' . $this->db->quoteTable('roles') . ' r ON r.id = ur.role_id'
            . ' WHERE ur.user_id IN (' . implode(', ', array_fill(0, count($userIds), '?')) . ') ORDER BY r.slug',
            $userIds,
        );
        $map = [];
        foreach ($rows as $row) {
            $map[Row::int($row, 'user_id')][] = Row::string($row, 'slug');
        }

        return $map;
    }

    /**
     * @return array<string, int> status => number of users
     */
    public function countByStatus(): array
    {
        $counts = [];
        foreach ($this->db->select('SELECT status, COUNT(*) AS n FROM ' . $this->db->quoteTable(self::TABLE) . ' WHERE deleted_at IS NULL GROUP BY status') as $row) {
            $counts[Row::string($row, 'status')] = Row::int($row, 'n');
        }

        return $counts;
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private function now(): string
    {
        return $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }
}
