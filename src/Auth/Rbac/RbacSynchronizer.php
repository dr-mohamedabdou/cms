<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Brings the permissions and system roles in the database in line with the
 * code (`rbac:sync`, run by the installer and after migrations). Grants for
 * existing permissions are never changed: only a newly created permission is
 * granted to its default roles.
 */
final readonly class RbacSynchronizer
{
    public function __construct(private Connection $db, private PermissionRegistry $registry, private ClockInterface $clock) {}

    /**
     * @return array{roles_created: list<string>, permissions_created: list<string>, permissions_updated: int, permissions_orphaned: list<string>}
     */
    public function sync(): array
    {
        return $this->db->transaction(function (): array {
            $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
            $rolesCreated = [];
            $roleIds = [];
            foreach (SystemRoles::definitions() as $slug => $role) {
                $id = $this->db->table('roles')->where('slug', $slug)->value('id');
                if ($id === null) {
                    $id = $this->db->table('roles')->insertGetId([
                        'slug' => $slug,
                        'name' => json_encode($role['name'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'description' => json_encode($role['description'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                        'is_system' => 1,
                        'requires_2fa' => $role['requires_2fa'] ? 1 : 0,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $rolesCreated[] = $slug;
                }
                $roleIds[$slug] = Row::scalarInt($id);
            }

            $existing = [];
            foreach ($this->db->table('permissions')->select('id', 'key')->get() as $row) {
                $existing[Row::string($row, 'key')] = Row::int($row, 'id');
            }

            $created = [];
            $updated = 0;
            foreach ($this->registry->all() as $key => $definition) {
                $values = [
                    'description' => json_encode($definition->description, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'source' => $this->registry->source($key),
                    'is_dangerous' => $definition->dangerous ? 1 : 0,
                ];
                if (isset($existing[$key])) {
                    $updated += $this->db->table('permissions')->where('id', $existing[$key])->update($values);

                    continue;
                }
                $permissionId = $this->db->table('permissions')->insertGetId(['key' => $key] + $values);
                foreach ($definition->defaultRoles as $slug) {
                    if (isset($roleIds[$slug])) {
                        $this->db->table('role_permissions')->insert(['role_id' => $roleIds[$slug], 'permission_id' => $permissionId]);
                    }
                }
                $created[] = $key;
            }

            $orphaned = array_values(array_diff(array_keys($existing), array_keys($this->registry->all())));

            return ['roles_created' => $rolesCreated, 'permissions_created' => $created, 'permissions_updated' => $updated, 'permissions_orphaned' => $orphaned];
        });
    }
}
