<?php

declare(strict_types=1);

namespace Cms\Update;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Auth\PermissionProviderInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Health\HealthCheckProviderInterface;

/**
 * Signed manual core updates with rollback (Phase 11, ADR-030).
 */
final class UpdateServiceProvider implements ServiceProviderInterface, PermissionProviderInterface, CommandProviderInterface, HealthCheckProviderInterface
{
    public function definitions(): array
    {
        return [];
    }

    public function permissions(): array
    {
        return UpdatePermissions::definitions();
    }

    public function commands(): array
    {
        return [
            Command\UpdateApplyCommand::class,
            Command\UpdateFinishCommand::class,
            Command\UpdateRollbackCommand::class,
            Command\UpdateStatusCommand::class,
        ];
    }

    public function healthChecks(): array
    {
        return [UpdateHealthCheck::class];
    }
}
