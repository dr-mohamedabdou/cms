<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Foundation\Application;

/**
 * Implemented by service providers that add reports (the core's own, and the
 * plugin runtime for PluginRegistrar::report()).
 *
 * @internal
 */
interface ReportProviderInterface
{
    /**
     * @return list<ReportDefinition>
     */
    public function reports(Application $app): array;
}
