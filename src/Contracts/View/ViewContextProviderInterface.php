<?php

declare(strict_types=1);

namespace Cms\Contracts\View;

/**
 * Implemented by service providers that contribute page variables.
 */
interface ViewContextProviderInterface
{
    /**
     * The view contexts this provider adds.
     *
     * @return list<class-string<ViewContextInterface>> resolved from the container
     */
    public function viewContexts(): array;
}
