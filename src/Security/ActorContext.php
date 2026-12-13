<?php

declare(strict_types=1);

namespace Cms\Security;

use Cms\Contracts\Auth\Actor;

/**
 * Holds the actor of the current request or command. Defaults to anonymous:
 * the console kernel and the installer switch to the system actor explicitly.
 *
 * A request authenticated by an API token also carries a permission
 * ceiling (the token's scopes): a user actor then holds only the
 * permissions that both their roles and the ceiling allow. Setting another
 * actor drops the ceiling.
 */
final class ActorContext
{
    private Actor $actor;

    /** @var (\Closure(string): bool)|null */
    private ?\Closure $ceiling = null;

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
        $this->ceiling = null;
    }

    /**
     * Sets $actor with a permission ceiling.
     *
     * @param \Closure(string): bool $ceiling
     */
    public function setRestricted(Actor $actor, \Closure $ceiling): void
    {
        $this->actor = $actor;
        $this->ceiling = $ceiling;
    }

    /** @return (\Closure(string): bool)|null */
    public function ceiling(): ?\Closure
    {
        return $this->ceiling;
    }

    /** Whether the ceiling, if any, allows $permission. */
    public function permits(string $permission): bool
    {
        return $this->ceiling === null || ($this->ceiling)($permission);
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
        [$previous, $ceiling] = [$this->actor, $this->ceiling];
        $this->actor = $actor;
        $this->ceiling = null;
        try {
            return $callback();
        } finally {
            [$this->actor, $this->ceiling] = [$previous, $ceiling];
        }
    }
}
