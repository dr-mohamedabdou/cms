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
    /** The signed-in user's admin language code, set by the authentication middleware. */
    public const string LOCALE_PREFERENCE = 'cms.locale_preference';
    /** The signed-in user's timezone, if they chose one. */
    public const string TIMEZONE_PREFERENCE = 'cms.timezone_preference';

    private function __construct() {}
}
