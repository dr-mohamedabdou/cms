<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Auth\User\User;
use Cms\Auth\User\UserRepository;
use Cms\Auth\User\UserStatus;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Gives content to another owner (ADR-035): one item, or every item a user
 * owns (optionally of one type). Needs `content.transfer`; a single item also
 * needs the right to edit it. The new owner must be an active user. Each
 * transfer is audited and the new owner is notified.
 */
final readonly class OwnershipService
{
    public function __construct(
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private UserRepository $users,
        private ContentAccess $access,
        private AuditLoggerInterface $audit,
        private NotifierInterface $notifier,
        private Connection $db,
        private ClockInterface $clock,
    ) {}

    /**
     * Active users who can receive content, by name.
     *
     * @return list<User>
     */
    public function candidates(int $limit = 500): array
    {
        return $this->users->activeByName('', $limit);
    }

    /**
     * Items a user owns, per content type key (trashed items included).
     *
     * @return array<string, int>
     */
    public function ownedCounts(User $user): array
    {
        $rows = $this->db->select(
            'SELECT t.`key`, COUNT(*) AS n FROM ' . $this->db->quoteTable('content_items') . ' i'
            . ' JOIN ' . $this->db->quoteTable('content_types') . ' t ON t.`id` = i.`content_type_id`'
            . ' WHERE i.`owner_id` = ? GROUP BY t.`key` ORDER BY t.`key`',
            [$user->id],
        );
        $counts = [];
        foreach ($rows as $row) {
            $counts[Row::string($row, 'key')] = Row::int($row, 'n');
        }

        return $counts;
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function transferItem(string $itemUuid, string $newOwnerUuid): ContentItem
    {
        $this->access->assertTransfer();
        [$item, $from, $to] = $this->db->transaction(function () use ($itemUuid, $newOwnerUuid): array {
            $item = $this->items->findByUuid($itemUuid, true) ?? throw ValidationException::single('item', 'validation.content.item');
            $type = $this->types->findById($item->typeId) ?? throw new \LogicException('An item without a type.');
            $this->access->assertEdit($type, $item);
            $to = $this->recipient($newOwnerUuid);
            $from = $item->ownerId === null ? null : $this->users->findById($item->ownerId);
            if ($from?->id === $to->id) {
                throw ValidationException::single('owner', 'validation.content.same_owner');
            }
            $this->items->update($item->id, ['owner_id' => $to->id, 'updated_at' => $this->clock->now()]);

            return [$this->items->findById($item->id, true) ?? throw new \LogicException('The item vanished.'), $from, $to];
        });
        $this->audit->record('content.ownership_transferred', 'content', $item->uuid, ['from' => $from?->uuid, 'to' => $to->uuid, 'count' => 1]);
        $this->notifier->notifyUser($to->uuid, new Notification(
            'content.ownership_received',
            Notification::INFO,
            ['title' => mb_substr($item->title, 0, 191)],
            '/admin/content/' . $item->typeKey . '/' . $item->uuid,
        ));

        return $item;
    }

    /**
     * Gives every item of one user (optionally of one type) to another.
     *
     * @return int the number of items transferred
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function transferAll(string $fromUuid, string $toUuid, ?string $typeKey = null): int
    {
        $this->access->assertTransfer();
        $from = $this->users->findByUuid($fromUuid) ?? throw ValidationException::single('from', 'validation.invalid');
        $to = $this->recipient($toUuid);
        if ($from->id === $to->id) {
            throw ValidationException::single('owner', 'validation.content.same_owner');
        }
        $typeId = null;
        if ($typeKey !== null && $typeKey !== '') {
            $typeId = ($this->types->find($typeKey) ?? throw ValidationException::single('type', 'validation.invalid'))->id;
        }
        $query = $this->db->table('content_items')->where('owner_id', $from->id);
        if ($typeId !== null) {
            $query->where('content_type_id', $typeId);
        }
        $count = $query->update(['owner_id' => $to->id, 'updated_at' => $this->clock->now()]);
        $this->audit->record('content.ownership_transferred', 'user', $from->uuid, ['from' => $from->uuid, 'to' => $to->uuid, 'type' => $typeKey === '' ? null : $typeKey, 'count' => $count]);
        if ($count > 0) {
            $this->notifier->notifyUser($to->uuid, new Notification(
                'content.ownership_received_many',
                Notification::INFO,
                ['count' => $count, 'from' => mb_substr($from->displayName, 0, 191)],
                '/admin/content',
            ));
        }

        return $count;
    }

    /** @throws ValidationException */
    private function recipient(string $uuid): User
    {
        $user = preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) === 1 ? $this->users->findByUuid($uuid) : null;
        if ($user === null || $user->status !== UserStatus::Active) {
            throw ValidationException::single('owner', 'validation.content.owner');
        }

        return $user;
    }
}
