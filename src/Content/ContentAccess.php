<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Auth\User\UserRepository;
use Cms\Content\Item\ContentItem;
use Cms\Content\Type\ContentType;
use Cms\Content\Workflow\Transition;
use Cms\Contracts\Auth\ActorType;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Auth\AuthorizerInterface;
use Cms\Security\ActorContext;

/**
 * Object-level content rules (ADR-025). "Own" means the current user is the
 * item's owner; the `_any` permissions apply to every item. The system actor
 * (console, scheduler) may do everything.
 */
final class ContentAccess
{
    /** @var array<string, ?int> actor uuid => user id */
    private array $userIds = [];

    public function __construct(
        private readonly AuthorizerInterface $authorizer,
        private readonly ActorContext $actors,
        private readonly UserRepository $users,
    ) {}

    /** The signed-in user's internal id, or null for the system and anonymous actors. */
    public function currentUserId(): ?int
    {
        $actor = $this->actors->actor();
        if ($actor->type !== ActorType::User || $actor->id === null) {
            return null;
        }

        return $this->userIds[$actor->id] ??= $this->users->findByUuid($actor->id)?->id;
    }

    /** The signed-in user's UUID, or null for the system and anonymous actors. */
    public function currentUserUuid(): ?string
    {
        $actor = $this->actors->actor();

        return $actor->type === ActorType::User ? $actor->id : null;
    }

    public function canView(): bool
    {
        return $this->authorizer->isAllowed(ContentPermissions::VIEW);
    }

    public function canCreate(ContentType $type): bool
    {
        return $this->authorizer->isAllowed($type->permission(ContentPermissions::CREATE));
    }

    public function canEdit(ContentType $type, ContentItem $item): bool
    {
        return $this->ownOrAny($type, $item, ContentPermissions::CREATE, ContentPermissions::EDIT_ANY);
    }

    public function canPublish(ContentType $type, ContentItem $item): bool
    {
        return $this->ownOrAny($type, $item, ContentPermissions::PUBLISH_OWN, ContentPermissions::PUBLISH_ANY);
    }

    public function canDelete(ContentType $type, ContentItem $item): bool
    {
        return $this->ownOrAny($type, $item, ContentPermissions::DELETE_OWN, ContentPermissions::DELETE_ANY);
    }

    public function canPurge(ContentType $type, ContentItem $item): bool
    {
        return $this->authorizer->isAllowed(ContentPermissions::PURGE) && $this->canDelete($type, $item);
    }

    public function canTransition(ContentType $type, ContentItem $item, Transition $transition): bool
    {
        return $transition->requires === Transition::EDIT ? $this->canEdit($type, $item) : $this->canPublish($type, $item);
    }

    public function isOwner(ContentItem $item): bool
    {
        $user = $this->currentUserId();

        return $user !== null && $item->ownerId === $user;
    }

    public function canTransfer(): bool
    {
        return $this->authorizer->isAllowed(ContentPermissions::TRANSFER);
    }

    /** @throws AuthorizationException */
    public function assertTransfer(): void
    {
        $this->authorizer->authorize(ContentPermissions::TRANSFER);
    }

    /** @throws AuthorizationException */
    public function assertView(): void
    {
        $this->authorizer->authorize(ContentPermissions::VIEW);
    }

    /** @throws AuthorizationException */
    public function assertCreate(ContentType $type): void
    {
        $this->authorizer->authorize($type->permission(ContentPermissions::CREATE));
    }

    /** @throws AuthorizationException */
    public function assertEdit(ContentType $type, ContentItem $item): void
    {
        if (!$this->canEdit($type, $item)) {
            throw new AuthorizationException($type->permission(ContentPermissions::EDIT_ANY));
        }
    }

    /** @throws AuthorizationException */
    public function assertPublish(ContentType $type, ContentItem $item): void
    {
        if (!$this->canPublish($type, $item)) {
            throw new AuthorizationException($type->permission(ContentPermissions::PUBLISH_ANY));
        }
    }

    /** @throws AuthorizationException */
    public function assertDelete(ContentType $type, ContentItem $item): void
    {
        if (!$this->canDelete($type, $item)) {
            throw new AuthorizationException($type->permission(ContentPermissions::DELETE_ANY));
        }
    }

    private function ownOrAny(ContentType $type, ContentItem $item, string $own, string $any): bool
    {
        if ($this->authorizer->isAllowed($type->permission($any))) {
            return true;
        }

        return $this->isOwner($item) && $this->authorizer->isAllowed($type->permission($own));
    }
}
