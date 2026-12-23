<?php

declare(strict_types=1);

namespace CmsEvents;

use Cms\Contracts\Workflow\TransitionContext;
use Cms\Contracts\Workflow\TransitionDecision;
use Cms\Contracts\Workflow\TransitionGuardInterface;
use Cms\Extension\Api\PluginContext;

/**
 * Refuses to submit or publish an event that ends before it starts. The
 * fields are checked when the event leaves the draft, since a field group
 * cannot compare two fields on save.
 */
final readonly class DatesGuard implements TransitionGuardInterface
{
    public function __construct(private PluginContext $context) {}

    public function decide(TransitionContext $context): TransitionDecision
    {
        if ($context->typeKey !== Schema::TYPE || $context->preview || !in_array($context->to, ['in_review', 'scheduled', 'published'], true)) {
            return TransitionDecision::allow();
        }
        $item = $this->context->content()->find($context->itemUuid);
        $fields = $item['fields'] ?? [];
        $fields = is_object($fields) ? get_object_vars($fields) : (is_array($fields) ? $fields : []);
        $start = EventView::date($fields['start'] ?? null);
        $end = EventView::date($fields['end'] ?? null);

        return $start !== null && $end !== null && $end < $start ? TransitionDecision::refuse('events.error.end_before_start') : TransitionDecision::allow();
    }

    public function record(TransitionContext $context, TransitionDecision $outcome): void {}
}
