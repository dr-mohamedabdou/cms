<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

use Cms\Contracts\Mail\MailerInterface;
use Cms\Contracts\Site\SiteContext;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The services a plugin may use at runtime. Each method that needs a
 * capability throws CapabilityNotGrantedException when the plugin does not
 * hold it.
 *
 * @api
 */
interface PluginContext
{
    /** The plugin's slug. */
    public function slug(): string;

    /** The plugin's installed version. */
    public function version(): string;

    /** Absolute path of the plugin's directory (read-only use). */
    public function path(): string;

    /** The current site. */
    public function site(): SiteContext;

    /** The clock: use it, never time() or new DateTime(), so tests can move time. */
    public function clock(): ClockInterface;

    /** The plugin's own log channel ("plugin.{slug}"). */
    public function logger(): LoggerInterface;

    /**
     * Translates a key from the plugin's lang files, or a core key.
     *
     * @param array<string, string|int|float> $parameters
     */
    public function translate(string $key, array $parameters = [], ?string $locale = null): string;

    /**
     * A date, or a date and time, as the site shows it in that language: in
     * the site's time zone, with the language's calendar and digits (ADR-038).
     * Styles are none, short, medium, long and full; a time style of "none"
     * gives the date only.
     */
    public function formatDate(\DateTimeInterface $value, string $language, string $dateStyle = 'medium', string $timeStyle = 'none'): string;

    /** The plugin's settings (namespace "plugin.{slug}"); always available. */
    public function settings(): PluginSettings;

    /** The plugin's own tables (capability database). */
    public function database(): Database\PluginDatabase;

    /** Content items as the REST API represents them (capabilities content.read and content.write). */
    public function content(): ContentAccess;

    /** Content types, field groups and taxonomies owned by the plugin (capability content.types). */
    public function contentModel(): ContentModel;

    /** Public user profiles (capability users.read). */
    public function users(): UserDirectory;

    /** The mailer (capability mail.send). */
    public function mailer(): MailerInterface;

    /** Admin notifications and e-mails to users, by UUID (capability notifications). */
    public function notifications(): PluginNotifier;

    /** Writes to the audit log as the current actor (capability audit.write). */
    public function audit(): PluginAudit;

    /** The plugin's private directory, storage/private/plugins/{slug} (capability filesystem.private). */
    public function files(): PluginFiles;

    /** Public media items: type, size, address and texts (capability media.read). */
    public function media(): MediaAccess;

    /** The site's redirects, listed and created as the acting user (capability redirects.manage). */
    public function redirects(): RedirectAccess;

    /** Twig rendering and HTTP responses. */
    public function http(): Http\Responder;

    /** The visitor of the current web request: CSRF token, session values, rate limit (capability routes.public). */
    public function visitor(): Http\Visitor;
}
