<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * Who is performing the current operation. The id is a public UUID for users,
 * never an internal auto-increment id.
 */
final readonly class Actor
{
    private function __construct(public ActorType $type, public ?string $id) {}

    public static function system(): self
    {
        return new self(ActorType::System, null);
    }

    public static function anonymous(): self
    {
        return new self(ActorType::Anonymous, null);
    }

    public static function user(string $uuid): self
    {
        return new self(ActorType::User, $uuid);
    }

    public function describe(): string
    {
        return $this->id === null ? $this->type->value : $this->type->value . ':' . $this->id;
    }
}
