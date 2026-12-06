<?php

declare(strict_types=1);

namespace Cms\Install;

enum InstallState: string
{
    case NotInstalled = 'not_installed';
    case Installed = 'installed';
    /** An identity exists but storage/installed.lock is missing: the installer stays closed. */
    case LockMissing = 'lock_missing';
    /** The lock is missing and the configured database cannot be reached to check for an identity. */
    case Unknown = 'unknown';
}
