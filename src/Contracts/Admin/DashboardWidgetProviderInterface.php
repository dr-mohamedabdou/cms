<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

/**
 * Implemented by service providers that add dashboard widgets.
 */
interface DashboardWidgetProviderInterface
{
    /**
     * The dashboard panels this provider adds.
     *
     * @return list<class-string<DashboardWidgetInterface>> resolved from the container
     */
    public function dashboardWidgets(): array;
}
