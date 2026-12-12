<?php

declare(strict_types=1);

namespace Cms\Foundation\Container;

use Cms\Foundation\Application;

/**
 * A provider with work to do once per request or command, after the
 * container is ready (the plugin engine boots plugins here). Application::boot()
 * calls it; the HTTP and console kernels call that before handling anything.
 */
interface BootableProviderInterface
{
    public function boot(Application $app): void;
}
