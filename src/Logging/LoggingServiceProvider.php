<?php

declare(strict_types=1);

namespace Cms\Logging;

use Cms\Foundation\Container\ServiceProviderInterface;
use Psr\Log\LoggerInterface;

use function DI\factory;

final class LoggingServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            LoggerInterface::class => factory([LoggerFactory::class, 'create']),
        ];
    }
}
