<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

/**
 * Who is performing the current operation. The id is a public UUID for users,
 * never an internal auto-increment id.
 */
final readonly class Actor
{
    /**
     * @param string $label human-readable snapshot for audit entries (survives user deletion)
     */
    private function __construct(public ActorType $type, public ?string $id, public string $label) {}

    /**
     * The system actor: the installer, the console and scheduled work.
     *
     * @param string $label what is acting, e.g. "console" or "installer"
     */
    public static function system(string $label = 'system'): self
    {
        return new self(ActorType::System, null, $label);
    }

    /** An anonymous visitor. */
    public static function anonymous(): self
    {
        return new self(ActorType::Anonymous, null, 'anonymous');
    }

    /** A signed-in user, by UUID. */
    public static function user(string $uuid, string $label = ''): self
    {
        return new self(ActorType::User, $uuid, $label !== '' ? $label : $uuid);
    }

    /**
     * A paired central platform, identified by its peer UUID.
     */
    public static function management(string $peerUuid, string $label = ''): self
    {
        return new self(ActorType::Management, $peerUuid, $label !== '' ? $label : $peerUuid);
    }

    /** A short description for logs, such as "user:{uuid}". */
    public function describe(): string
    {
        return $this->id === null ? $this->type->value : $this->type->value . ':' . $this->id;
    }
}
