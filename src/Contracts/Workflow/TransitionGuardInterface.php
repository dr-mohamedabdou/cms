<?php

declare(strict_types=1);

namespace Cms\Contracts\Workflow;

/**
 * Adds approval rules to content workflow transitions (ADR-035). A plugin
 * registers one with PluginRegistrar::transitionGuard() (capability
 * workflow.guard).
 *
 * The core first checks the transition itself (state, permission, comment),
 * then asks every guard to decide(). Any refusal refuses the transition;
 * otherwise any hold holds it: the step is accepted and recorded, but the
 * item keeps its state. A guard can only narrow what the core allows.
 * After the outcome is known, record() runs for every guard inside the same
 * database transaction as the change. A guard that throws refuses the
 * transition (it fails closed).
 */
interface TransitionGuardInterface
{
    /**
     * Decides on a transition. It must not change anything: it is also asked
     * which transitions to offer on the edit screen.
     */
    public function decide(TransitionContext $context): TransitionDecision;

    /**
     * Called inside the transaction once the outcome is final (allowed or
     * held; nothing is called for a refused transition).
     */
    public function record(TransitionContext $context, TransitionDecision $outcome): void;
}
