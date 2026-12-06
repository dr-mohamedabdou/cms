<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Contracts\Validation\ValidationException;

/**
 * Creates, edits and deletes roles (ADR-024).
 *
 * - The Super Administrator role holds every permission implicitly and cannot be edited.
 * - System roles keep their names; their permissions and 2FA requirement can change.
 * - Only custom roles that nobody holds can be deleted.
 * - To prevent privilege escalation, anyone but a super administrator (or the
 *   system actor) may only grant or revoke permissions they hold themselves.
 */
final readonly class RoleService
{
    private const string SLUG = '/^[a-z][a-z0-9_]{1,63}$/D';

    public function __construct(
        private RoleRepository $roles,
        private AuthorizerInterface $authorizer,
        private RbacAuthorizer $rbac,
        private AuditLoggerInterface $audit,
    ) {}

    /**
     * @param array<string, string> $name language code => name (at least one)
     * @param array<string, string> $description
     * @param list<string> $permissions
     *
     * @throws ValidationException
     */
    public function create(string $slug, array $name, array $description, bool $requiresTwoFactor, array $permissions): Role
    {
        $this->authorizer->authorize(CorePermissions::ROLES_MANAGE);
        $errors = [];
        if (preg_match(self::SLUG, $slug) !== 1) {
            $errors['slug'] = 'roles.error.slug';
        } elseif ($this->roles->find($slug) !== null) {
            $errors['slug'] = 'roles.error.slug_taken';
        }
        [$name, $description, $permissions, $textErrors] = $this->normalize($name, $description, $permissions);
        $errors += $textErrors;
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->assertCanChange([], $permissions);

        $this->roles->create($slug, $name, $description, $requiresTwoFactor, $permissions);
        $this->audit->record('role.created', 'role', $slug, ['name' => $name, 'permissions' => $permissions, 'requires_2fa' => $requiresTwoFactor]);

        return $this->roles->find($slug) ?? throw new \LogicException('The role was not stored.');
    }

    /**
     * @param array<string, string> $name ignored for system roles
     * @param array<string, string> $description ignored for system roles
     * @param list<string> $permissions
     *
     * @throws ValidationException
     */
    public function update(string $slug, array $name, array $description, bool $requiresTwoFactor, array $permissions): Role
    {
        $this->authorizer->authorize(CorePermissions::ROLES_MANAGE);
        $role = $this->require($slug);
        if ($role->isSuperAdmin()) {
            throw ValidationException::single('role', 'roles.error.super_admin_fixed');
        }
        [$name, $description, $permissions, $errors] = $this->normalize($role->isSystem ? $role->name : $name, $role->isSystem ? $role->description : $description, $permissions);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
        $this->assertCanChange($role->permissions, $permissions);

        $this->roles->update($slug, $role->isSystem ? null : $name, $role->isSystem ? null : $description, $requiresTwoFactor, $permissions);
        $this->rbac->forget();
        $this->audit->record('role.updated', 'role', $slug, [
            'granted' => array_values(array_diff($permissions, $role->permissions)),
            'revoked' => array_values(array_diff($role->permissions, $permissions)),
            'requires_2fa' => $requiresTwoFactor,
            'name' => $role->isSystem ? null : $name,
        ]);

        return $this->require($slug);
    }

    /**
     * @throws ValidationException for system roles and roles that users hold
     */
    public function delete(string $slug): void
    {
        $this->authorizer->authorize(CorePermissions::ROLES_MANAGE);
        $role = $this->require($slug);
        if ($role->isSystem) {
            throw ValidationException::single('role', 'roles.error.system_role');
        }
        if ($role->userCount > 0) {
            throw ValidationException::single('role', 'roles.error.in_use');
        }
        $this->assertCanChange($role->permissions, []);
        $this->roles->delete($slug);
        $this->rbac->forget();
        $this->audit->record('role.deleted', 'role', $slug, ['permissions' => $role->permissions]);
    }

    /**
     * @param list<string> $before
     * @param list<string> $after
     */
    private function assertCanChange(array $before, array $after): void
    {
        $changed = array_merge(array_diff($after, $before), array_diff($before, $after));
        foreach ($changed as $permission) {
            if (!$this->authorizer->isAllowed($permission)) {
                throw ValidationException::single('permissions', 'roles.error.not_held');
            }
        }
    }

    /**
     * @param array<string, string> $name
     * @param array<string, string> $description
     * @param list<string> $permissions
     *
     * @return array{0: array<string, string>, 1: array<string, string>, 2: list<string>, 3: array<string, string>}
     */
    private function normalize(array $name, array $description, array $permissions): array
    {
        [$name, $errors] = self::texts($name, 64, 'name_');
        [$description, $descriptionErrors] = self::texts($description, 255, 'description_');
        $errors += $descriptionErrors;
        if ($name === []) {
            $errors['name'] = 'roles.error.name_required';
        }

        $known = array_column($this->roles->permissions(), 'key');
        $permissions = array_values(array_unique($permissions));
        sort($permissions);
        if (array_diff($permissions, $known) !== []) {
            $errors['permissions'] = 'roles.error.unknown_permission';
        }

        return [$name, $description, $permissions, $errors];
    }

    /**
     * @param array<string, string> $texts language code => text
     *
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function texts(array $texts, int $max, string $fieldPrefix): array
    {
        $result = [];
        $errors = [];
        foreach ($texts as $code => $text) {
            $text = trim($text);
            if (preg_match('/^[a-z]{2,3}(-[a-z0-9]{2,8})?$/D', $code) !== 1) {
                continue;
            }
            if (mb_strlen($text) > $max || preg_match('/[\p{Cc}\p{Cf}]/u', $text) === 1) {
                $errors[$fieldPrefix . $code] = 'validation.too_long';
            } elseif ($text !== '') {
                $result[$code] = $text;
            }
        }

        return [$result, $errors];
    }

    private function require(string $slug): Role
    {
        return $this->roles->find($slug) ?? throw ValidationException::single('role', 'roles.error.unknown');
    }
}
