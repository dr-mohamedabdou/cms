<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

/**
 * Implemented by service providers that add admin navigation entries.
 */
interface AdminMenuProviderInterface
{
    /**
     * The admin menu entries this provider adds.
     *
     * @return list<AdminMenuItem>
     */
    public function adminMenu(): array;
}
