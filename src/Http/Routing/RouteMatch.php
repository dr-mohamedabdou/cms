<?php

declare(strict_types=1);

namespace Cms\Http\Routing;

final readonly class RouteMatch
{
    /**
     * @param array<string, string> $parameters URL-decoded placeholder values
     */
    public function __construct(
        public Route $route,
        public array $parameters,
    ) {}
}
