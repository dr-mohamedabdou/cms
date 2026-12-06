<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Contracts\Auth\Actor;

/**
 * Holds the actor of the current request or command. Defaults to anonymous:
 * the console kernel and the installer switch to the system actor explicitly.
 */
final class ActorContext
{
    private Actor $actor;

    public function __construct()
    {
        $this->actor = Actor::anonymous();
    }

    public function actor(): Actor
    {
        return $this->actor;
    }

    public function set(Actor $actor): void
    {
        $this->actor = $actor;
    }

    /**
     * Runs $callback as $actor and restores the previous actor afterwards.
     *
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function runAs(Actor $actor, callable $callback): mixed
    {
        $previous = $this->actor;
        $this->actor = $actor;
        try {
            return $callback();
        } finally {
            $this->actor = $previous;
        }
    }
}
