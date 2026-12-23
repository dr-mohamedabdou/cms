<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Http;

/**
 * The visitor of the current web request (ADR-033), for plugins that take
 * input from the public site: the session's CSRF token, values kept in the
 * visitor's session under the plugin's own prefix, the page path and a rate
 * limit. Reached through PluginContext::visitor() (capability routes.public).
 *
 * Outside a web request (console, scheduler) there is no session: active()
 * is false, csrfToken() and path() are "", get() and pull() return null and
 * put() keeps nothing. attempt() still counts, keyed to "unknown".
 *
 * Using the session (csrfToken(), put()) gives the visitor a session cookie,
 * so the page is not stored in the page cache.
 *
 * @api
 */
interface Visitor
{
    /** Whether the request has a session (false outside a web request and for /api). */
    public function active(): bool;

    /** The token to send as the "_csrf" form field; "" without a session. */
    public function csrfToken(): string;

    /** The current route path ("/contact", "/ar/…"), without the base path and query; "" outside a request. */
    public function path(): string;

    /**
     * A query-string parameter of the current request (ADR-039), for blocks
     * that offer a GET search form: the value as text, without control
     * characters, at most 200 characters; "" when it is absent, not a single
     * value, not UTF-8, or outside a request. Names match
     * /^[a-z0-9_.-]{1,64}$/D. Print it escaped, like any visitor input.
     */
    public function query(string $name): string;

    /**
     * The address of a site path ("/forms/submit/…") as a link or form
     * action: the path with the directory the site is served from.
     */
    public function url(string $path): string;

    /**
     * A value kept for this visitor. Keys match /^[a-z0-9_.-]{1,64}$/D and are
     * kept apart from other plugins' keys.
     */
    public function get(string $key): mixed;

    /**
     * Keeps a value (null, scalars and arrays of them, at most 64 KiB as
     * JSON) for this visitor until it is pulled or the session ends. Null
     * removes it.
     */
    public function put(string $key, mixed $value): void;

    /** Returns a value and removes it (for messages shown once after a redirect). */
    public function pull(string $key): mixed;

    /**
     * Counts one attempt at an action named $name (/^[a-z0-9_.-]{1,64}$/D)
     * for this visitor's address and returns whether it is allowed: false
     * once $max attempts were made within $seconds (1 to 86400). The plugin
     * never sees the address; the stored key is hashed.
     */
    public function attempt(string $name, int $max, int $seconds): bool;
}
