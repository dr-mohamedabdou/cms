<?php

declare(strict_types=1);

namespace Cms\Auth\Rbac;

use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Security\ActorContext;

/**
 * Role-based authorization for the current actor (SECURITY.md §5):
 *  - the system actor (installer, console) may do everything;
 *  - an active user holds the permissions of their roles, and a Super
 *    Administrator holds every permission, both within the permission
 *    ceiling of an API token, if the request has one;
 *  - anyone else holds none.
 */
final class RbacAuthorizer implements AuthorizerInterface
{
    /** @var array<string, array{super: bool, permissions: array<string, true>}> */
    private array $cache = [];

    public function __construct(private readonly ActorContext $actors, private readonly UserRepository $users) {}

    public function authorize(string $permission): void
    {
        if (!$this->isAllowed($permission)) {
            throw new AuthorizationException($permission);
        }
    }

    public function isAllowed(string $permission): bool
    {
        $actor = $this->actors->actor();

        return match ($actor->type) {
            ActorType::System => true,
            ActorType::Anonymous => false,
            ActorType::User => $actor->id !== null && $this->actors->permits($permission) && $this->userHolds($actor->id, $permission),
            // A paired platform holds no role: only the ceiling its scopes set (none in Release 1).
            ActorType::Management => $actor->id !== null && $this->actors->ceiling() !== null && $this->actors->permits($permission),
        };
    }

    public function isSuperAdmin(string $uuid): bool
    {
        return $this->grants($uuid)['super'];
    }

    /**
     * Drops cached grants, after roles or permissions changed.
     */
    public function forget(): void
    {
        $this->cache = [];
    }

    private function userHolds(string $uuid, string $permission): bool
    {
        $grants = $this->grants($uuid);

        return $grants['super'] || isset($grants['permissions'][$permission]);
    }

    /**
     * @return array{super: bool, permissions: array<string, true>}
     */
    private function grants(string $uuid): array
    {
        if (!isset($this->cache[$uuid])) {
            $user = $this->users->findByUuid($uuid);
            $this->cache[$uuid] = $user === null || $user->status !== UserStatus::Active
                ? ['super' => false, 'permissions' => []]
                : [
                    'super' => in_array(SystemRoles::SUPER_ADMIN, $this->users->roleSlugs($user->id), true),
                    'permissions' => array_fill_keys($this->users->permissionKeys($user->id), true),
                ];
        }

        return $this->cache[$uuid];
    }
}
