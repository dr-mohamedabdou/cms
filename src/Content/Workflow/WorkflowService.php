<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Content\ContentAccess;
use Cms\Content\Item\ContentIndexer;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Event\DomainEvent;
use Cms\Contracts\Notification\Notification;
use Cms\Contracts\Notification\NotifierInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Moves items through their type's workflow (ADR-025) and runs scheduled
 * publishing. A transition into `published` publishes the working revision;
 * with a future `publish_at` the item is `scheduled` instead.
 */
final readonly class WorkflowService
{
    public const int MAX_COMMENT = 5000;

    public function __construct(
        private ContentItemRepository $items,
        private ContentTypeRepository $types,
        private WorkflowRepository $workflows,
        private ContentIndexer $indexer,
        private ContentAccess $access,
        private AuditLoggerInterface $audit,
        private NotifierInterface $notifier,
        private Connection $db,
        private ClockInterface $clock,
        private EventDispatcherInterface $events,
    ) {}

    /**
     * Transitions the current actor may apply to the item now.
     *
     * @return array<string, Transition>
     */
    public function available(ContentItem $item): array
    {
        $type = $this->typeOf($item);
        if ($item->isTrashed()) {
            return [];
        }

        return array_filter(
            $this->workflowOf($type)->from($item->status),
            fn(Transition $t): bool => $this->access->canTransition($type, $item, $t),
        );
    }

    /**
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function apply(string $uuid, string $transitionKey, string $comment = ''): ContentItem
    {
        $comment = trim(str_replace(["\r\n", "\r"], "\n", $comment));
        [$item, $transition, $from] = $this->db->transaction(function () use ($uuid, $transitionKey, $comment): array {
            $item = $this->items->findByUuid($uuid, true) ?? throw ValidationException::single('item', 'validation.content.item');
            $type = $this->typeOf($item);
            if ($item->isTrashed()) {
                throw ValidationException::single('item', 'validation.content.trashed');
            }
            $transition = $this->workflowOf($type)->from($item->status)[$transitionKey] ?? throw ValidationException::single('transition', 'validation.content.transition');
            if (!$this->access->canTransition($type, $item, $transition)) {
                throw new AuthorizationException($type->permission($transition->requires === Transition::EDIT ? 'edit_any' : 'publish_any'));
            }
            if ($transition->commentRequired && $comment === '') {
                throw ValidationException::single('comment', 'validation.content.comment_required');
            }
            if (mb_strlen($comment) > self::MAX_COMMENT || preg_match('/[^\P{Cc}\n\t]/u', $comment) === 1) {
                throw ValidationException::single('comment', 'validation.too_long');
            }
            $now = $this->clock->now();
            $values = ['status' => $transition->to, 'updated_at' => $now];
            if ($transition->to === ContentStatus::PUBLISHED) {
                if ($item->currentRevisionId === null) {
                    throw ValidationException::single('item', 'validation.content.no_revision');
                }
                $values['published_revision_id'] = $item->currentRevisionId;
                if ($item->publishAt !== null && $item->publishAt > $now) {
                    $values['status'] = ContentStatus::SCHEDULED;
                } else {
                    $values['published_at'] = $item->publishedAt ?? $now;
                }
            }
            $this->items->update($item->id, $values);
            $this->event($item, $transition->key, $item->status, $values['status'], $comment, $item->currentRevisionId);
            $updated = $this->items->findById($item->id) ?? throw new \LogicException('The item vanished.');
            if (isset($values['published_revision_id'])) {
                $this->indexer->index($updated);
            }

            return [$updated, $transition, $item->status];
        });
        $this->audit->record('content.transition', 'content', $item->uuid, ['transition' => $transition->key, 'from' => $from, 'to' => $item->status]);
        $payload = ['uuid' => $item->uuid, 'type' => $item->typeKey, 'language' => $item->language];
        $this->events->dispatch(new DomainEvent('content.item.transitioned', $payload + ['transition' => $transition->key, 'from' => $from, 'to' => $item->status]));
        if ($item->status === 'published' && $from !== 'published') {
            $this->events->dispatch(new DomainEvent('content.item.published', $payload));
        } elseif ($from === 'published' && $item->status !== 'published') {
            $this->events->dispatch(new DomainEvent('content.item.unpublished', $payload));
        }
        $this->notifyOwner($item, $transition->key, $comment);

        return $item;
    }

    /**
     * Publishes scheduled items whose time has come and unpublishes items
     * whose unpublish time has passed. Runs as the system actor.
     *
     * @return array{published: int, unpublished: int}
     */
    public function runSchedule(int $limit = 500): array
    {
        $now = $this->clock->now();
        $published = 0;
        foreach ($this->items->dueForPublish($now, $limit) as $id) {
            $done = $this->db->transaction(function () use ($id, $now): bool {
                $item = $this->items->findById($id, true);
                if ($item === null || $item->status !== ContentStatus::SCHEDULED || $item->publishAt === null || $item->publishAt > $now) {
                    return false;
                }
                $this->items->update($id, ['status' => ContentStatus::PUBLISHED, 'published_at' => $item->publishedAt ?? $item->publishAt, 'updated_at' => $now]);
                $this->event($item, 'scheduled_publish', ContentStatus::SCHEDULED, ContentStatus::PUBLISHED, '', $item->publishedRevisionId);

                return true;
            });
            $published += $done ? 1 : 0;
        }
        $unpublished = 0;
        foreach ($this->items->dueForUnpublish($now, $limit) as $id) {
            $done = $this->db->transaction(function () use ($id, $now): bool {
                $item = $this->items->findById($id, true);
                if ($item === null || $item->unpublishAt === null || $item->unpublishAt > $now || !in_array($item->status, [ContentStatus::PUBLISHED, ContentStatus::SCHEDULED], true)) {
                    return false;
                }
                $this->items->update($id, ['status' => ContentStatus::DRAFT, 'unpublish_at' => null, 'updated_at' => $now]);
                $this->event($item, 'scheduled_unpublish', $item->status, ContentStatus::DRAFT, '', $item->publishedRevisionId);

                return true;
            });
            $unpublished += $done ? 1 : 0;
        }
        if ($published + $unpublished > 0) {
            $this->audit->record('content.schedule_run', null, null, ['published' => $published, 'unpublished' => $unpublished]);
        }

        return ['published' => $published, 'unpublished' => $unpublished];
    }

    /**
     * Workflow history, newest first.
     *
     * @return list<array{transition: string, from: string, to: string, actor: ?string, comment: ?string, created_at: \DateTimeImmutable}>
     */
    public function history(ContentItem $item, int $limit = 50): array
    {
        $events = $this->db->quoteTable('workflow_events');
        $users = $this->db->quoteTable('users');
        $rows = $this->db->select(
            "SELECT e.*, u.`display_name` AS actor_name FROM {$events} e LEFT JOIN {$users} u ON u.`id` = e.`actor_id` WHERE e.`content_item_id` = ? ORDER BY e.`id` DESC LIMIT " . max(1, $limit),
            [$item->id],
        );

        return array_map(static fn(array $row): array => [
            'transition' => Row::string($row, 'transition'),
            'from' => Row::string($row, 'from_state'),
            'to' => Row::string($row, 'to_state'),
            'actor' => Row::nullableString($row, 'actor_name'),
            'comment' => Row::nullableString($row, 'comment'),
            'created_at' => new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
        ], $rows);
    }

    public function workflowOf(ContentType $type): Workflow
    {
        return $this->workflows->find($type->workflowId) ?? throw new \LogicException(sprintf('Content type "%s" has no workflow.', $type->key));
    }

    private function typeOf(ContentItem $item): ContentType
    {
        return $this->types->findById($item->typeId) ?? throw new \LogicException('An item without a type.');
    }

    private function event(ContentItem $item, string $transition, string $from, string $to, string $comment, ?int $revisionId): void
    {
        $this->db->table('workflow_events')->insert([
            'content_item_id' => $item->id,
            'revision_id' => $revisionId,
            'transition' => $transition,
            'from_state' => $from,
            'to_state' => $to,
            'actor_id' => $this->access->currentUserId(),
            'comment' => $comment === '' ? null : $comment,
            'created_at' => $this->clock->now(),
        ]);
    }

    private function notifyOwner(ContentItem $item, string $transition, string $comment): void
    {
        if (!in_array($transition, ['approve', 'reject'], true) || $item->ownerId === null || $this->access->isOwner($item)) {
            return;
        }
        $owner = $this->db->table('users')->where('id', $item->ownerId)->value('uuid');
        if (!is_string($owner)) {
            return;
        }
        $this->notifier->notifyUser(IdGenerator::bytesToUuid($owner), new Notification(
            $transition === 'approve' ? 'content.approved' : 'content.rejected',
            $transition === 'approve' ? Notification::SUCCESS : Notification::WARNING,
            ['title' => mb_substr($item->title, 0, 191), 'comment' => mb_substr($comment, 0, 500)],
            '/admin/content/' . $item->typeKey . '/' . $item->uuid,
        ));
    }
}
