<?php

declare(strict_types=1);

namespace Cms\Auth;

enum LoginResult
{
    case Success;
    case TwoFactorRequired;
    /** Wrong credentials, or an account that cannot sign in. Deliberately vague. */
    case Failed;
    /** Too many attempts from this address, or the account is temporarily locked. */
    case Throttled;
}
