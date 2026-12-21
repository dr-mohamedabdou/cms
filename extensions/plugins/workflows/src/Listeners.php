<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Extension\Api\Event\PluginEvent;
use Cms\Extension\Api\PluginContext;

/**
 * Public events, after the change was committed: tells the reviewers of a
 * level when it starts (by notification and e-mail), and sends a round
 * back to level one when the item is edited during review.
 *
 * @phpstan-import-type Round from Store
 */
final class Listeners
{
    /** content.item.transitioned and content.item.transition_held */
    public function stepped(PluginEvent $event, PluginContext $context): void
    {
        $round = (new Store($context))->takeNotice($event->string('uuid'));
        if ($round !== null) {
            self::tell($context, $round, 'waiting', true);
        }
    }

    /**
     * content.item.saved: an edit during review needs every level again. A
     * save that wrote no new revision (the editor's "Save and approve" with
     * nothing changed) leaves the review as it is.
     */
    public function saved(PluginEvent $event, PluginContext $context): void
    {
        $store = new Store($context);
        $round = $store->openRound($event->string('uuid'));
        if ($round === null || $event->string('status') !== 'in_review' || $event->string('revision') === (string) $round['revision_number']) {
            return;
        }
        $store->moveTo($round['id'], 0, null, (int) $event->string('revision'));
        $round = $store->takeNotice($round['item']);
        if ($round !== null) {
            self::tell($context, $round, 'changed', true);
        }
    }

    /**
     * Notifies the reviewers of the round's current level who have not
     * approved it yet.
     *
     * @param Round $round
     *
     * @return int how many were told
     */
    public static function tell(PluginContext $context, array $round, string $key, bool $email): int
    {
        $level = $round['levels'][$round['level']] ?? null;
        if ($level === null) {
            return 0;
        }
        $told = 0;
        foreach (self::pending($round, (new Store($context))->approvals($round['id'], $round['revision'])) as $reviewer) {
            $sent = $context->notifications()->notify($reviewer, $key, [
                'title' => mb_substr($round['title'], 0, 191),
                'level' => $round['level'] + 1,
                'levels' => count($round['levels']),
            ], self::link($round), $email);
            $told += $sent ? 1 : 0;
        }

        return $told;
    }

    /**
     * The reviewers of the round's current level who can still approve it:
     * not yet approved, not the owner (unless the plan allows it) and not
     * an approver of an earlier level (unless the plan allows it). The same
     * rules as ApprovalGuard.
     *
     * @param Round $round
     * @param array<int, list<string>> $approvals
     *
     * @return list<string>
     */
    public static function pending(array $round, array $approvals): array
    {
        $level = $round['levels'][$round['level']] ?? null;
        if ($level === null) {
            return [];
        }
        $earlier = [];
        foreach ($approvals as $index => $users) {
            if ($index < $round['level']) {
                $earlier = array_merge($earlier, $users);
            }
        }

        return array_values(array_filter($level['reviewers'], static fn(string $r): bool => !in_array($r, $approvals[$round['level']] ?? [], true)
            && ($round['allow_owner'] || $r !== $round['owner'])
            && ($round['allow_repeat'] || !in_array($r, $earlier, true))));
    }

    /**
     * @param Round $round
     */
    public static function link(array $round): string
    {
        return '/admin/content/' . $round['type'] . '/' . $round['item'];
    }
}
