<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Capabilities a plugin can request in plugin.json (`permissions`).
 * They are a contract and a review aid, not a sandbox (SECURITY.md §8.1).
 *
 * @api
 */
final class Capability
{
    /** Own tables through PluginContext::database() and migrations. */
    public const string DATABASE = 'database';
    /** PluginContext::contentModel(): own content types and taxonomies. */
    public const string CONTENT_TYPES = 'content.types';
    /** PluginContext::content(): reading items in the REST API representation, plus types() and outline(), subject to the acting user's permissions. */
    public const string CONTENT_READ = 'content.read';
    /** PluginContext::content(): creating and changing items, subject to the acting user's permissions. */
    public const string CONTENT_WRITE = 'content.write';
    /** PluginRegistrar::block() and PluginRegistrar::pattern(): block types and patterns. */
    public const string BLOCKS = 'blocks';
    /** PluginRegistrar::field(): field types. */
    public const string FIELDS = 'fields';
    /** Public routes under /{slug}, and PluginContext::visitor(). */
    public const string ROUTES_PUBLIC = 'routes.public';
    /** REST routes under /api/v1/ext/{slug}. */
    public const string ROUTES_API = 'routes.api';
    /** Admin pages under /admin/ext/{slug} and admin menu entries. */
    public const string ADMIN_PAGES = 'admin.pages';
    /** The plugin's own settings namespace, plugin.{slug} (always granted). */
    public const string SETTINGS = 'settings';
    /** PluginContext::users(): public profiles and permission checks, never hashes or secrets. */
    public const string USERS_READ = 'users.read';
    /** PluginContext::mailer(): sending mail. */
    public const string MAIL_SEND = 'mail.send';
    /** PluginContext::files(): private files in storage/private/plugins/{slug}. */
    public const string FILESYSTEM_PRIVATE = 'filesystem.private';
    /** PluginContext::audit(): audit entries named {slug_with_underscores}.{action}. */
    public const string AUDIT_WRITE = 'audit.write';
    /** PluginRegistrar::twigFunction(): functions for themes. */
    public const string TWIG_EXTENSIONS = 'twig.extensions';
    /** PluginRegistrar::task(): scheduled tasks named plugin.{slug}.{name}. */
    public const string SCHEDULER = 'scheduler';
    /** PluginRegistrar::searchBackend(): a search engine administrators can choose. */
    public const string SEARCH_BACKEND = 'search.backend';
    /** PluginRegistrar::transitionGuard(): allowing, refusing or holding content workflow steps. */
    public const string WORKFLOW_GUARD = 'workflow.guard';
    /** PluginContext::notifications(): admin notifications to users, optionally by e-mail. */
    public const string NOTIFICATIONS = 'notifications';
    /** PluginRegistrar::report(): a report under Reports, with the core's screen, chart, exports and audit. */
    public const string REPORTS = 'reports';
    /** PluginContext::media(): reading public media items (type, size, address, texts). */
    public const string MEDIA_READ = 'media.read';
    /** PluginContext::redirects(): listing and creating redirects through the core redirects manager, as the acting user. */
    public const string REDIRECTS_MANAGE = 'redirects.manage';

    /** Capabilities this version of the CMS provides. */
    public const array AVAILABLE = [
        self::DATABASE, self::CONTENT_TYPES, self::CONTENT_READ, self::CONTENT_WRITE, self::BLOCKS, self::FIELDS,
        self::ROUTES_PUBLIC, self::ROUTES_API, self::ADMIN_PAGES, self::SETTINGS, self::USERS_READ, self::MAIL_SEND,
        self::FILESYSTEM_PRIVATE, self::AUDIT_WRITE, self::TWIG_EXTENSIONS, self::SCHEDULER, self::SEARCH_BACKEND, self::WORKFLOW_GUARD, self::NOTIFICATIONS, self::REPORTS, self::MEDIA_READ, self::REDIRECTS_MANAGE,
    ];

    /** Documented capabilities that need features this version does not have yet (ADR-029). */
    public const array NOT_YET_AVAILABLE = ['http.outbound', 'audit.read'];

    private function __construct() {}
}
