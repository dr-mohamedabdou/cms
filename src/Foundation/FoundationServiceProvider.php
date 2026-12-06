<?php

declare(strict_types=1);

namespace Cms\Foundation;

use Cms\Foundation\Clock\SystemClock;
use Cms\Foundation\Container\ServiceProviderInterface;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

use function DI\autowire;
use function DI\get;

final class FoundationServiceProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            ClockInterface::class => get(SystemClock::class),
            SystemClock::class => autowire(),
            IdGenerator::class => autowire(),
            RequestContext::class => autowire(),
        ];
    }
}
