<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

/**
 * Implemented by service providers that add admin navigation entries.
 */
interface AdminMenuProviderInterface
{
    /**
     * @return list<AdminMenuItem>
     */
    public function adminMenu(): array;
}
