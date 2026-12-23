<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Event;

/**
 * Public filters and theme hooks available in this version.
 *
 * @api
 */
final class Filters
{
    /**
     * Value: list of {loc: absolute URL, lastmod: ?string, alternates: array<lang, URL>}; args: language.
     * Entries a plugin adds must be URLs of this site.
     */
    public const string SITEMAP_ENTRIES = 'sitemap.entries';
    /** Value: the API representation of an item (array); args: none. */
    public const string API_CONTENT_RESOURCE = 'api.content.resource';
    /** Value: the rendered HTML of an item's blocks (string, trusted); args: item uuid. */
    public const string CONTENT_RENDER_BLOCKS = 'content.render.blocks';

    public const array ALL = [self::SITEMAP_ENTRIES, self::API_CONTENT_RESOURCE, self::CONTENT_RENDER_BLOCKS];

    /** In the page's <head>: {{ hook('head') }}. */
    public const string HOOK_HEAD = 'theme.head';
    /** Before </body>: {{ hook('body_end') }}. */
    public const string HOOK_BODY_END = 'theme.body_end';

    public const array HOOKS = [self::HOOK_HEAD, self::HOOK_BODY_END];

    private function __construct() {}
}
