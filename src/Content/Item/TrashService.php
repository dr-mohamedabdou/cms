<?php

declare(strict_types=1);

namespace Cms\Content\Item;

use Cms\Content\ContentAccess;
use Cms\Content\ContentPermissions;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Event\DomainEvent;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Trash, restore and permanent deletion (ADR-025). The trash keeps the
 * status an item had, and restoring puts it back.
 */
final readonly class TrashService
{
    public function __construct(
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private ContentAccess $access,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
        private ItemSeoRepository $seo,
    ) {}

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function trash(string $uuid): ContentItem
    {
        $item = $this->db->transaction(function () use ($uuid): ContentItem {
            $item = $this->lock($uuid);
            $this->access->assertDelete($this->typeOf($item), $item);
            if ($item->isTrashed()) {
                return $item;
            }
            $now = $this->clock->now();
            $this->items->update($item->id, ['status' => ContentStatus::TRASH, 'trashed_status' => $item->status, 'deleted_at' => $now, 'updated_at' => $now]);

            return $this->items->findById($item->id) ?? $item;
        });
        $this->audit->record('content.trashed', 'content', $item->uuid, ['type' => $item->typeKey, 'previous' => $item->trashedStatus]);
        $this->events->dispatch(new DomainEvent('content.item.deleted', ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language]));

        return $item;
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function restore(string $uuid): ContentItem
    {
        $item = $this->db->transaction(function () use ($uuid): ContentItem {
            $item = $this->lock($uuid);
            $this->access->assertDelete($this->typeOf($item), $item);
            if (!$item->isTrashed()) {
                return $item;
            }
            $status = in_array($item->trashedStatus, ContentStatus::ALL, true) && $item->trashedStatus !== ContentStatus::TRASH ? $item->trashedStatus : ContentStatus::DRAFT;
            $this->items->update($item->id, ['status' => $status, 'trashed_status' => null, 'deleted_at' => null, 'updated_at' => $this->clock->now()]);

            return $this->items->findById($item->id) ?? $item;
        });
        $this->audit->record('content.restored', 'content', $item->uuid, ['type' => $item->typeKey, 'status' => $item->status]);
        $this->events->dispatch(new DomainEvent('content.item.restored', ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language]));

        return $item;
    }

    /**
     * Deletes a trashed item for good, with its revisions and history.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function purge(string $uuid): void
    {
        $item = $this->db->transaction(function () use ($uuid): ContentItem {
            $item = $this->lock($uuid);
            $type = $this->typeOf($item);
            if (!$this->access->canPurge($type, $item)) {
                throw new AuthorizationException(ContentPermissions::PURGE);
            }
            if (!$item->isTrashed()) {
                throw ValidationException::single('item', 'validation.content.not_trashed');
            }
            if ($this->items->hasChildren($item->id)) {
                throw ValidationException::single('item', 'validation.content.has_children');
            }
            // Revisions point back at the item and the item at its revisions: clear the item's side first.
            $this->items->update($item->id, ['current_revision_id' => null, 'published_revision_id' => null]);
            $this->items->delete($item->id);
            $this->seo->delete($item->id);
            $this->events->dispatch(new ContentPurged($item->id, $item->uuid));

            return $item;
        });
        $this->audit->record('content.purged', 'content', $item->uuid, ['type' => $item->typeKey, 'title' => mb_substr($item->title, 0, 191), 'language' => $item->language]);
    }

    private function lock(string $uuid): ContentItem
    {
        return $this->items->findByUuid($uuid, true) ?? throw ValidationException::single('item', 'validation.content.item');
    }

    private function typeOf(ContentItem $item): ContentType
    {
        return $this->types->findById($item->typeId) ?? throw new \LogicException('An item without a type.');
    }
}
