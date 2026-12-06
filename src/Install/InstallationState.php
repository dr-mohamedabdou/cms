<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Database\DatabaseConfig;
use Cms\Platform\Identity\IdentityRepository;

/**
 * Decides whether the installer may run (SECURITY.md §2, ADR-022): only when the
 * lock file is absent AND no installation identity exists, so deleting the lock
 * file alone never reopens the installer.
 */
final class InstallationState
{
    private ?InstallState $state = null;

    public function __construct(
        private readonly LockFile $lock,
        private readonly DatabaseConfig $database,
        private readonly IdentityRepository $identities,
    ) {}

    public function state(): InstallState
    {
        return $this->state ??= $this->detect();
    }

    public function installerIsOpen(): bool
    {
        return $this->state() === InstallState::NotInstalled;
    }

    private function detect(): InstallState
    {
        if ($this->lock->exists()) {
            return InstallState::Installed;
        }
        if (!$this->database->isConfigured()) {
            return InstallState::NotInstalled;
        }
        try {
            return $this->identities->exists() ? InstallState::LockMissing : InstallState::NotInstalled;
        } catch (\Throwable) {
            return InstallState::Unknown;
        }
    }
}
