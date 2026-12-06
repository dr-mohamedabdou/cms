<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Validation\ValidationException;
use Cms\Security\ActorContext;

/**
 * Object-level rules for changing users, on top of RBAC permissions:
 *  - nobody changes their own roles or status (another administrator must);
 *  - only a Super Administrator (or the system) changes a Super Administrator
 *    or grants the Super Administrator role;
 *  - the last active Super Administrator cannot be demoted or suspended.
 */
final readonly class UserPolicy
{
    public function __construct(private ActorContext $actors, private RbacAuthorizer $authorizer, private UserRepository $users) {}

    /**
     * @param list<string> $newRoles
     */
    public function assertCanChangeRoles(User $target, array $newRoles): void
    {
        $this->assertNotSelf($target);
        $targetIsSuper = in_array(SystemRoles::SUPER_ADMIN, $this->users->roleSlugs($target->id), true);
        $grantsSuper = in_array(SystemRoles::SUPER_ADMIN, $newRoles, true);
        if (($targetIsSuper || $grantsSuper) && !$this->actorIsSuperAdmin()) {
            throw ValidationException::single('roles', 'users.error.super_admin_only');
        }
        if ($targetIsSuper && !$grantsSuper) {
            $this->assertNotLastSuperAdmin($target);
        }
    }

    public function assertCanChangeStatus(User $target, bool $deactivating): void
    {
        $this->assertNotSelf($target);
        if (in_array(SystemRoles::SUPER_ADMIN, $this->users->roleSlugs($target->id), true)) {
            if (!$this->actorIsSuperAdmin()) {
                throw ValidationException::single('user', 'users.error.super_admin_only');
            }
            if ($deactivating) {
                $this->assertNotLastSuperAdmin($target);
            }
        }
    }

    /**
     * @param list<string> $roles
     */
    public function assertCanGrantOnCreate(array $roles): void
    {
        if (in_array(SystemRoles::SUPER_ADMIN, $roles, true) && !$this->actorIsSuperAdmin()) {
            throw ValidationException::single('roles', 'users.error.super_admin_only');
        }
    }

    private function assertNotSelf(User $target): void
    {
        $actor = $this->actors->actor();
        if ($actor->type === ActorType::User && $actor->id === $target->uuid) {
            throw ValidationException::single('user', 'users.error.not_self');
        }
    }

    private function assertNotLastSuperAdmin(User $target): void
    {
        if ($target->status->value === 'active' && $this->users->countActiveSuperAdmins() <= 1) {
            throw ValidationException::single('roles', 'users.error.last_super_admin');
        }
    }

    private function actorIsSuperAdmin(): bool
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::System
            || ($actor->type === ActorType::User && $actor->id !== null && $this->authorizer->isSuperAdmin($actor->id));
    }
}
