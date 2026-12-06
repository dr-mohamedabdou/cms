<?php

declare(strict_types=1);

namespace Cms\Auth\User;

enum UserStatus: string
{
    case Active = 'active';
    case Invited = 'invited';
    case Suspended = 'suspended';
}
