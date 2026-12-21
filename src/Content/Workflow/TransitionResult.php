<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Content\Item\ContentItem;
use Cms\Contracts\Workflow\TransitionDecision;

/**
 * The outcome of a transition: the item after it, and the hold when a guard
 * accepted the step but kept the item in its state (ADR-035).
 */
final readonly class TransitionResult
{
    public function __construct(
        public ContentItem $item,
        public ?TransitionDecision $held = null,
    ) {}
}
