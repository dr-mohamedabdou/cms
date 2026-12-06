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
    public const string SITE = 'cms.site';
    public const string SESSION = 'cms.session';
    public const string USER = 'cms.user';

    private function __construct() {}
}
