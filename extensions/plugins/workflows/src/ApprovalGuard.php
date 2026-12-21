<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Contracts\Workflow\TransitionContext;
use Cms\Contracts\Workflow\TransitionDecision;
use Cms\Contracts\Workflow\TransitionGuardInterface;
use Cms\Extension\Api\PluginContext;

/**
 * Multi-level approval (ADR-035). For an item covered by a review plan:
 *  - "submit" opens a round;
 *  - "approve" by a reviewer of the current level is held until the last
 *    level is complete, then allowed;
 *  - someone who is not a reviewer of the current level is refused, as are
 *    the owner and a second approval by the same person, unless the plan
 *    allows them;
 *  - publishing a draft or an archived item directly is refused unless the
 *    actor holds workflows.bypass (which also closes an open round);
 *  - "reject" closes the round.
 * The system actor (console, scheduled tasks, starter packs) is not limited.
 *
 * @phpstan-import-type Plan from Store
 * @phpstan-import-type Round from Store
 * @phpstan-import-type Level from Store
 */
final readonly class ApprovalGuard implements TransitionGuardInterface
{
    public const string BYPASS = 'workflows.bypass';

    private Store $store;

    public function __construct(private PluginContext $context)
    {
        $this->store = new Store($context);
    }

    public function decide(TransitionContext $context): TransitionDecision
    {
        if ($context->actorUuid === null) {
            return TransitionDecision::allow();
        }
        if ($context->transition === 'approve' && $context->from === 'in_review') {
            return $this->approval($context);
        }
        if ($context->publishes() && in_array($context->from, ['draft', 'archived'], true) && $this->covered($context)) {
            return $this->context->users()->can(self::BYPASS) ? TransitionDecision::allow() : TransitionDecision::refuse('workflows.refused.review_required');
        }

        return TransitionDecision::allow();
    }

    public function record(TransitionContext $context, TransitionDecision $outcome): void
    {
        $item = $context->itemUuid;
        if ($context->to === 'in_review' && $context->from !== 'in_review') {
            $plan = Matcher::best($this->store->plansFor($context->typeKey), $context);
            if ($plan !== null) {
                $this->store->open($plan, $item, $context->title, $context->typeKey, $context->language, $context->ownerUuid, $context->revisionUuid, $context->revisionNumber);
            } else {
                $this->store->closeOpen($item, Store::CLOSED);
            }

            return;
        }
        if ($context->transition === 'approve' && $context->from === 'in_review' && $context->actorUuid !== null) {
            $round = $this->roundFor($context);
            if ($round === null) {
                return;
            }
            $approvals = $this->store->approvals($round['id'], $context->revisionUuid);
            $level = Store::reached($round['levels'], $approvals);
            if ($level < count($round['levels']) && in_array($context->actorUuid, $round['levels'][$level]['reviewers'], true)) {
                $this->store->approve($round['id'], $level, $context->actorUuid, $context->revisionUuid);
                $approvals[$level][] = $context->actorUuid;
            }
            if ($outcome->isHeld()) {
                $next = Store::reached($round['levels'], $approvals);
                if ($next !== $round['level'] || $round['revision'] !== $context->revisionUuid) {
                    $this->store->moveTo($round['id'], $next, $context->revisionUuid, $context->revisionNumber, $context->title);
                }
            } else {
                $this->store->closeOpen($item, Store::APPROVED);
            }

            return;
        }
        if ($context->from === 'in_review' && $context->to !== 'in_review') {
            $this->store->closeOpen($item, $context->transition === 'reject' ? Store::REJECTED : Store::CLOSED);
        } elseif ($context->publishes()) {
            $this->store->closeOpen($item, Store::CLOSED);
        }
    }

    private function approval(TransitionContext $context): TransitionDecision
    {
        $round = $this->store->openRound($context->itemUuid);
        if ($round === null) {
            $plan = Matcher::best($this->store->plansFor($context->typeKey), $context);
            if ($plan === null) {
                return TransitionDecision::allow();
            }
            $round = self::virtual($plan, $context);
        }
        if ($this->context->users()->can(self::BYPASS)) {
            return TransitionDecision::allow();
        }
        $levels = $round['levels'];
        if ($levels === []) {
            return TransitionDecision::allow();
        }
        $actor = (string) $context->actorUuid;
        $approvals = $round['id'] === 0 ? [] : $this->store->approvals($round['id'], $context->revisionUuid);
        $level = Store::reached($levels, $approvals);
        if ($level >= count($levels)) {
            return TransitionDecision::allow();
        }
        if (!in_array($actor, $levels[$level]['reviewers'], true)) {
            return TransitionDecision::refuse('workflows.refused.not_reviewer');
        }
        if (!$round['allow_owner'] && $context->ownerUuid === $actor) {
            return TransitionDecision::refuse('workflows.refused.owner');
        }
        if (in_array($actor, $approvals[$level] ?? [], true)) {
            return TransitionDecision::refuse('workflows.refused.already');
        }
        if (!$round['allow_repeat']) {
            foreach ($approvals as $earlier => $users) {
                if ($earlier < $level && in_array($actor, $users, true)) {
                    return TransitionDecision::refuse('workflows.refused.repeat');
                }
            }
        }
        $approvals[$level][] = $actor;
        $next = Store::reached($levels, $approvals);
        if ($next >= count($levels)) {
            return TransitionDecision::allow();
        }

        return TransitionDecision::hold('workflows.held', ['level' => $level + 1, 'levels' => count($levels)]);
    }

    private function covered(TransitionContext $context): bool
    {
        return $this->store->openRound($context->itemUuid) !== null
            || Matcher::best($this->store->plansFor($context->typeKey), $context) !== null;
    }

    /**
     * The open round, or one opened now for an item that was submitted
     * before its plan existed (or before the module was active).
     *
     * @return Round|null
     */
    private function roundFor(TransitionContext $context): ?array
    {
        $round = $this->store->openRound($context->itemUuid);
        if ($round !== null) {
            return $round;
        }
        $plan = Matcher::best($this->store->plansFor($context->typeKey), $context);
        if ($plan === null) {
            return null;
        }
        $this->store->open($plan, $context->itemUuid, $context->title, $context->typeKey, $context->language, $context->ownerUuid, $context->revisionUuid, $context->revisionNumber);

        return $this->store->openRound($context->itemUuid);
    }

    /**
     * A round that is not stored yet, to decide on the first approval of an
     * item submitted before its plan existed.
     *
     * @param Plan $plan
     *
     * @return Round
     */
    private static function virtual(array $plan, TransitionContext $context): array
    {
        return [
            'id' => 0, 'uuid' => '', 'item' => $context->itemUuid, 'title' => $context->title, 'type' => $context->typeKey,
            'language' => $context->language, 'plan' => $plan['uuid'], 'levels' => $plan['levels'], 'escalation' => $plan['escalation'],
            'allow_owner' => $plan['allow_owner'], 'allow_repeat' => $plan['allow_repeat'], 'owner' => $context->ownerUuid,
            'revision' => $context->revisionUuid, 'revision_number' => $context->revisionNumber, 'status' => Store::OPEN, 'level' => 0, 'level_started_at' => '', 'reminders' => 0,
            'escalated' => false, 'created_at' => '',
        ];
    }

    /**
     * A level's name in the site's default language, or the fallback.
     *
     * @param Level $level
     */
    public static function name(array $level, string $fallback, ?string $locale = null): string
    {
        $name = ($locale !== null ? $level['name'][$locale] ?? null : null) ?? $level['name']['en'] ?? reset($level['name']);

        return is_string($name) && trim($name) !== '' ? $name : $fallback;
    }
}
