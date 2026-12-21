<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime\Services;

use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Extension\Api\UserDirectory;
use Cms\Foundation\Application;
use Cms\Security\ActorContext;

/**
 * @internal
 */
final readonly class UserDirectoryService implements UserDirectory
{
    public function __construct(private Application $app) {}

    public function find(string $uuid): ?array
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $user = $this->app->make(UserRepository::class)->findByUuid($uuid);

        return $user === null ? null : self::profile($user);
    }

    public function current(): ?array
    {
        $actor = $this->app->make(ActorContext::class)->actor();
        if ($actor->type !== ActorType::User || $actor->id === null) {
            return null;
        }

        return $this->find($actor->id);
    }

    public function can(string $permission): bool
    {
        return $this->app->make(AuthorizerInterface::class)->isAllowed($permission);
    }

    public function search(string $text, int $limit = 20): array
    {
        $text = trim(mb_substr($text, 0, 100));

        return array_map(self::profile(...), $this->app->make(UserRepository::class)->activeByName($text, $limit));
    }

    public function holds(string $uuid, string $permission): bool
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return false;
        }
        $users = $this->app->make(UserRepository::class);
        $user = $users->findByUuid($uuid);

        return $user !== null && $user->status === UserStatus::Active && $users->holdsPermission($user->id, $permission);
    }

    /**
     * @return array{uuid: string, display_name: string, locale: string|null}
     */
    private static function profile(User $user): array
    {
        return ['uuid' => $user->uuid, 'display_name' => $user->displayName, 'locale' => $user->adminLocale];
    }
}
