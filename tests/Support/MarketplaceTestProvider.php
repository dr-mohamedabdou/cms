<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Extension\Marketplace\RegistryTransport;
use Cms\Foundation\Container\ServiceProviderInterface;

use function DI\create;
use function DI\get;

/**
 * Replaces the registry transport with FakeRegistryTransport.
 */
final class MarketplaceTestProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            FakeRegistryTransport::class => create(),
            RegistryTransport::class => get(FakeRegistryTransport::class),
        ];
    }
}
