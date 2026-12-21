<?php

declare(strict_types=1);

namespace Fixture\Gatekeeper;

use Cms\Contracts\Workflow\TransitionContext;
use Cms\Contracts\Workflow\TransitionDecision;
use Cms\Contracts\Workflow\TransitionGuardInterface;
use Cms\Extension\Api\PluginContext;

/**
 * A guard configured through static properties, so that the settings
 * outlast a test's simulated requests:
 *  - $refuse: transitions it refuses;
 *  - $steps: how many approvals "approve" needs (each one but the last is held);
 *  - $failing: decide() throws; $failingRecord: record() throws.
 */
final class Gate implements TransitionGuardInterface
{
    /** @var list<string> */
    public static array $refuse = [];

    public static int $steps = 1;

    public static bool $failing = false;

    public static bool $failingRecord = false;

    /** @var list<TransitionContext> */
    public static array $asked = [];

    /** @var list<array{transition: string, outcome: string, actor: ?string}> */
    public static array $recorded = [];

    /** @var array<string, int> approvals per revision */
    public static array $approvals = [];

    public static ?string $slug = null;

    public function __construct(PluginContext $context)
    {
        self::$slug = $context->slug();
    }

    public static function reset(): void
    {
        self::$refuse = [];
        self::$steps = 1;
        self::$failing = false;
        self::$failingRecord = false;
        self::$asked = [];
        self::$recorded = [];
        self::$approvals = [];
    }

    public function decide(TransitionContext $context): TransitionDecision
    {
        self::$asked[] = $context;
        if (self::$failing) {
            throw new \RuntimeException('The gate is stuck.');
        }
        if (in_array($context->transition, self::$refuse, true)) {
            return TransitionDecision::refuse('gatekeeper.refused');
        }
        if ($context->transition === 'approve') {
            $done = self::$approvals[(string) $context->revisionUuid] ?? 0;
            if ($done + 1 < self::$steps) {
                return TransitionDecision::hold('gatekeeper.held', ['step' => $done + 1, 'steps' => self::$steps]);
            }
        }

        return TransitionDecision::allow();
    }

    public function record(TransitionContext $context, TransitionDecision $outcome): void
    {
        if (self::$failingRecord) {
            throw new \RuntimeException('The gate cannot write.');
        }
        if ($context->transition === 'approve') {
            $key = (string) $context->revisionUuid;
            self::$approvals[$key] = (self::$approvals[$key] ?? 0) + 1;
        }
        self::$recorded[] = ['transition' => $context->transition, 'outcome' => $outcome->outcome, 'actor' => $context->actorUuid];
    }
}
