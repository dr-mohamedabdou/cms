<?php

declare(strict_types=1);

namespace Cms\Contracts\View;

/**
 * Implemented by service providers that contribute page variables.
 */
interface ViewContextProviderInterface
{
    /**
     * @return list<class-string<ViewContextInterface>> resolved from the container
     */
    public function viewContexts(): array;
}
