<?php

declare(strict_types=1);

namespace Cms\Testing\Support;

use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Site\SiteContextResolverInterface;
use Cms\Foundation\Container\ServiceProviderInterface;
use Psr\Http\Message\ServerRequestInterface;

use function DI\value;

/**
 * Test double: a fixed SiteContext, so HTTP tests of an "installed" site need no database.
 *
 * @internal the core's own test support; a plugin's tests use PluginTestCase
 */
final class FixedSiteContextProvider implements ServiceProviderInterface
{
    public function definitions(): array
    {
        return [
            SiteContextResolverInterface::class => value(new class implements SiteContextResolverInterface {
                public function resolve(?ServerRequestInterface $request = null): SiteContext
                {
                    return new SiteContext('Test site', 'http://localhost', 'en', ['en', 'ar'], 'UTC', 'default', null, 'testing');
                }
            }),
        ];
    }
}
