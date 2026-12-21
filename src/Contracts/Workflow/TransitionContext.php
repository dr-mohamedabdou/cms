<?php

declare(strict_types=1);

namespace Cms\Contracts\Workflow;

/**
 * A workflow transition a guard is asked about (ADR-035).
 */
final readonly class TransitionContext
{
    /**
     * @param string $translationGroup the UUID shared by the item's translations
     * @param list<string> $ancestorUuids the item's parents, nearest first
     * @param list<string> $ancestorGroups the parents' translation groups, in the same order
     * @param bool $preview true when the core only asks which transitions to offer
     * @param int $revisionNumber the item's revision count, as content.item.saved reports it
     */
    public function __construct(
        public string $itemUuid,
        public string $translationGroup,
        public string $typeKey,
        public string $language,
        public string $title,
        public string $transition,
        public string $from,
        public string $to,
        public ?string $revisionUuid,
        public array $ancestorUuids,
        public array $ancestorGroups,
        public ?string $ownerUuid,
        public ?string $actorUuid,
        public string $comment = '',
        public bool $preview = false,
        public int $revisionNumber = 0,
    ) {}

    /** Whether the transition would publish the item (or schedule it). */
    public function publishes(): bool
    {
        return $this->to === 'published';
    }
}
