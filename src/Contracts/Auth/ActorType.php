<?php

declare(strict_types=1);

namespace Cms\Contracts\Auth;

enum ActorType: string
{
    /** Trusted operator actions: the installer and the console. */
    case System = 'system';
    case Anonymous = 'anonymous';
    /** Authenticated user (Phase 4). */
    case User = 'user';
    /** A paired central platform calling the management API (Phase 11, ADR-030). */
    case Management = 'management';
}
