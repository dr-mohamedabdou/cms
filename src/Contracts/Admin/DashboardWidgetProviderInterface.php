<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

/**
 * Implemented by service providers that add dashboard widgets.
 */
interface DashboardWidgetProviderInterface
{
    /**
     * @return list<class-string<DashboardWidgetInterface>> resolved from the container
     */
    public function dashboardWidgets(): array;
}
