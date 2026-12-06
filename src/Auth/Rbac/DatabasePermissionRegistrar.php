<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Contracts\Auth\PermissionRegistrarInterface;
use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Writes run-time permissions to the permissions table, the same way
 * RbacSynchronizer writes static ones. A permission defined by a provider
 * can never be removed here: unregister() only touches rows of the source.
 */
final readonly class DatabasePermissionRegistrar implements PermissionRegistrarInterface
{
    public function __construct(private Connection $db, private RbacAuthorizer $authorizer) {}

    public function register(array $definitions, string $source): array
    {
        $source = substr($source, 0, 96);

        $created = $this->db->transaction(function () use ($definitions, $source): array {
            $created = [];
            foreach ($definitions as $definition) {
                if ($this->db->table('permissions')->where('key', $definition->key)->exists()) {
                    continue;
                }
                $id = $this->db->table('permissions')->insertGetId([
                    'key' => $definition->key,
                    'description' => json_encode($definition->description, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
                    'source' => $source,
                    'is_dangerous' => $definition->dangerous ? 1 : 0,
                ]);
                foreach ($definition->defaultRoles as $slug) {
                    $roleId = $this->db->table('roles')->where('slug', $slug)->value('id');
                    if ($roleId !== null) {
                        $this->db->table('role_permissions')->insert(['role_id' => Row::scalarInt($roleId), 'permission_id' => $id]);
                    }
                }
                $created[] = $definition->key;
            }

            return $created;
        });
        $this->authorizer->forget();

        return $created;
    }

    public function unregister(array $keys, string $source): void
    {
        if ($keys === []) {
            return;
        }
        $this->db->transaction(function () use ($keys, $source): void {
            $ids = array_map(
                static fn(array $row): int => Row::int($row, 'id'),
                $this->db->table('permissions')->select('id')->whereIn('key', $keys)->where('source', substr($source, 0, 96))->get(),
            );
            if ($ids !== []) {
                $this->db->table('permissions')->whereIn('id', $ids)->delete(); // grants cascade
            }
        });
        $this->authorizer->forget();
    }
}
