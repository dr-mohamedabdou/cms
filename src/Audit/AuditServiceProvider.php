<?php

declare(strict_types=1);

namespace Cms\Audit;

use Cms\Console\CommandProviderInterface;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\get;

final class AuditServiceProvider implements ServiceProviderInterface, CommandProviderInterface
{
    public function definitions(): array
    {
        return [
            AuditLoggerInterface::class => get(AuditLogger::class),
        ];
    }

    public function commands(): array
    {
        return [Command\AuditVerifyCommand::class];
    }
}
