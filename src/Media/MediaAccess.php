<?php

declare(strict_types=1);

namespace Cms\Media;

use Cms\Auth\User\UserRepository;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Security\ActorContext;

/**
 * Object-level media rules (ADR-026): uploaders may edit and delete their own
 * items; `media.edit_any` and `media.delete` cover everyone's; private items
 * also need `media.private`.
 *
 * @internal
 */
final class MediaAccess
{
    /** @var array<string, ?int> */
    private array $userIds = [];

    public function __construct(
        private readonly AuthorizerInterface $authorizer,
        private readonly ActorContext $actors,
        private readonly UserRepository $users,
    ) {}

    public function currentUserId(): ?int
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::User || $actor->id === null) {
            return null;
        }

        return $this->userIds[$actor->id] ??= $this->users->findByUuid($actor->id)?->id;
    }

    public function can(string $permission): bool
    {
        return $this->authorizer->isAllowed($permission);
    }

    public function canSee(MediaItem $item): bool
    {
        return $this->can(MediaPermissions::VIEW) && (!$item->isPrivate() || $this->can(MediaPermissions::PRIVATE));
    }

    public function canEdit(MediaItem $item): bool
    {
        return $this->canSee($item) && ($this->can(MediaPermissions::EDIT_ANY) || ($this->isOwn($item) && $this->can(MediaPermissions::UPLOAD)));
    }

    public function canDelete(MediaItem $item): bool
    {
        return $this->canSee($item) && ($this->can(MediaPermissions::DELETE) || ($this->isOwn($item) && $this->can(MediaPermissions::UPLOAD)));
    }

    /** @throws AuthorizationException */
    public function assertSee(MediaItem $item): void
    {
        $this->authorizer->authorize(MediaPermissions::VIEW);
        if ($item->isPrivate()) {
            $this->authorizer->authorize(MediaPermissions::PRIVATE);
        }
    }

    /** @throws AuthorizationException */
    public function assertEdit(MediaItem $item): void
    {
        $this->assertSee($item);
        if (!$this->canEdit($item)) {
            throw new AuthorizationException(MediaPermissions::EDIT_ANY);
        }
    }

    /** @throws AuthorizationException */
    public function assertDelete(MediaItem $item): void
    {
        $this->assertSee($item);
        if (!$this->canDelete($item)) {
            throw new AuthorizationException(MediaPermissions::DELETE);
        }
    }

    private function isOwn(MediaItem $item): bool
    {
        $user = $this->currentUserId();

        return $user !== null && $item->uploadedBy === $user;
    }
}
