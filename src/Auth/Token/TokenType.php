<?php

declare(strict_types=1);

namespace Cms\Auth\Token;

enum TokenType: string
{
    case PasswordReset = 'password_reset';
    case Invite = 'invite';

    public function lifetimeSeconds(): int
    {
        return match ($this) {
            self::PasswordReset => 3600,
            self::Invite => 7 * 86400,
        };
    }
}
