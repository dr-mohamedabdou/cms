<?php

declare(strict_types=1);

namespace CmsWorkflows;

use Cms\Contracts\Workflow\TransitionContext;

/**
 * Finds the review plan for an item (ADR-035): plans of its type, for its
 * language or every language, for the whole type or a section the item is
 * in (the section's root item or anything below it, in any translation).
 * The deepest section wins, then a language-specific plan.
 *
 * @phpstan-import-type Plan from Store
 */
final class Matcher
{
    /**
     * @param list<Plan> $plans
     *
     * @return Plan|null
     */
    public static function best(array $plans, TransitionContext $context): ?array
    {
        $best = null;
        $bestScore = null;
        foreach ($plans as $plan) {
            if ($plan['type'] !== $context->typeKey || ($plan['language'] !== null && $plan['language'] !== $context->language)) {
                continue;
            }
            if ($plan['section'] === null) {
                $depth = 0;
            } elseif ($plan['section'] === $context->translationGroup) {
                $depth = 1000;
            } else {
                $position = array_search($plan['section'], $context->ancestorGroups, true);
                if ($position === false) {
                    continue;
                }
                // Nearest ancestors come first, so a lower position is a deeper section.
                $depth = 999 - $position;
            }
            $score = $depth * 2 + ($plan['language'] !== null ? 1 : 0);
            if ($bestScore === null || $score > $bestScore) {
                $best = $plan;
                $bestScore = $score;
            }
        }

        return $best;
    }
}
