<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Contracts\Workflow\TransitionContext;
use Cms\Contracts\Workflow\TransitionDecision;
use Cms\Contracts\Workflow\TransitionGuardInterface;
use Cms\Foundation\Application;
use Psr\Log\LoggerInterface;

/**
 * The registered transition guards (ADR-035). Decisions are combined: any
 * refusal refuses, otherwise any hold holds. A guard that cannot be built or
 * that throws refuses: guards are approval controls, so they fail closed.
 *
 * @internal
 */
final class TransitionGuards
{
    public const string FAILED = 'content.transition.guard_failed';

    /** @var array<string, TransitionGuardInterface|null>|null */
    private ?array $guards = null;

    /**
     * @param array<string, \Closure(): TransitionGuardInterface> $factories
     */
    public function __construct(
        private readonly array $factories,
        private readonly LoggerInterface $logger,
    ) {}

    public static function fromProviders(Application $app): self
    {
        $factories = [];
        foreach ($app->providersImplementing(TransitionGuardProviderInterface::class) as $provider) {
            $factories += $provider->transitionGuards();
        }

        return new self($factories, $app->make(LoggerInterface::class));
    }

    public function isEmpty(): bool
    {
        return $this->factories === [];
    }

    /**
     * The combined decision of every guard.
     */
    public function decide(TransitionContext $context): TransitionDecision
    {
        $held = null;
        foreach ($this->guards() as $source => $guard) {
            if ($guard === null) {
                return TransitionDecision::refuse(self::FAILED);
            }
            try {
                $decision = $guard->decide($context);
            } catch (\Throwable $e) {
                $this->logger->error('The transition guard {source} failed.', ['source' => $source, 'exception' => $e]);

                return TransitionDecision::refuse(self::FAILED);
            }
            if ($decision->isRefused()) {
                return $decision;
            }
            if ($decision->isHeld()) {
                $held ??= $decision;
            }
        }

        return $held ?? TransitionDecision::allow();
    }

    /**
     * Tells every guard the final outcome. Exceptions propagate, so the
     * caller's transaction is rolled back.
     */
    public function record(TransitionContext $context, TransitionDecision $outcome): void
    {
        foreach ($this->guards() as $guard) {
            $guard?->record($context, $outcome);
        }
    }

    /**
     * @return array<string, TransitionGuardInterface|null> null for a guard that could not be built
     */
    private function guards(): array
    {
        if ($this->guards === null) {
            $this->guards = [];
            foreach ($this->factories as $source => $factory) {
                try {
                    $this->guards[$source] = $factory();
                } catch (\Throwable $e) {
                    $this->logger->error('The transition guard {source} could not be built.', ['source' => $source, 'exception' => $e]);
                    $this->guards[$source] = null;
                }
            }
        }

        return $this->guards;
    }
}
