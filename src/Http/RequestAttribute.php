<?php

declare(strict_types=1);

namespace Cms\Http;

/**
 * Names of PSR-7 request attributes set by core middleware.
 */
final class RequestAttribute
{
    public const string REQUEST_ID = 'cms.request_id';
    public const string ROUTE_MATCH = 'cms.route_match';

    private function __construct() {}
}
