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
    /**
     * Value: a list of item UUIDs to leave out of the sitemaps, in every
     * language (at most 1,000 are used); args: none (ADR-041). Only items
     * are left out, never the home page or archives.
     */
    public const string SITEMAP_EXCLUDE = 'sitemap.exclude';
    /** Value: the API representation of an item (array); args: none. */
    public const string API_CONTENT_RESOURCE = 'api.content.resource';
    /**
     * Value: the blocks about to be rendered (the stored block array); args:
     * the language code, and the item when the blocks are the body of the
     * item whose page is shown ({uuid, type, language}), otherwise null.
     * Blocks a plugin adds are rendered like stored blocks, by their types.
     */
    public const string CONTENT_RENDER_BLOCKS = 'content.render.blocks';
    /**
     * Value: the schema.org nodes for an item's page (list of arrays), after
     * the core's breadcrumbs and article; args: the item ({uuid, type,
     * language, url}, url absolute). Printed escaped by seo_head().
     */
    public const string SEO_STRUCTURED_DATA = 'seo.structured_data';
    /**
     * Value: an item page's {canonical: absolute URL, robots: {noindex: bool,
     * nofollow: bool}}; args: the item ({uuid, type, language, url}, url
     * absolute). A plugin may replace canonical with another absolute http(s)
     * URL (anything else is ignored) and may add noindex or nofollow, never
     * remove them (ADR-041). og:url follows the canonical address.
     */
    public const string SEO_HEAD = 'seo.head';

    public const array ALL = [self::SITEMAP_ENTRIES, self::SITEMAP_EXCLUDE, self::API_CONTENT_RESOURCE, self::CONTENT_RENDER_BLOCKS, self::SEO_STRUCTURED_DATA, self::SEO_HEAD];

    /** In the page's <head>: {{ hook('head') }}. */
    public const string HOOK_HEAD = 'theme.head';
    /** Before </body>: {{ hook('body_end') }}. */
    public const string HOOK_BODY_END = 'theme.body_end';

    /**
     * In a list card, in place of the publication date: {{ hook('card_meta', {item: entry}) }}.
     * The variables hold the listed item as the theme sees it (title, url, fields, ...);
     * a theme shows its own date when no plugin prints anything (ADR-038).
     */
    public const string HOOK_CARD_META = 'theme.card_meta';

    public const array HOOKS = [self::HOOK_HEAD, self::HOOK_BODY_END, self::HOOK_CARD_META];

    private function __construct() {}
}
