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
    public const string DATABASE = 'database';
    public const string CONTENT_TYPES = 'content.types';
    public const string CONTENT_READ = 'content.read';
    public const string CONTENT_WRITE = 'content.write';
    public const string BLOCKS = 'blocks';
    public const string FIELDS = 'fields';
    public const string ROUTES_PUBLIC = 'routes.public';
    public const string ROUTES_API = 'routes.api';
    public const string ADMIN_PAGES = 'admin.pages';
    public const string SETTINGS = 'settings';
    public const string USERS_READ = 'users.read';
    public const string MAIL_SEND = 'mail.send';
    public const string FILESYSTEM_PRIVATE = 'filesystem.private';
    public const string AUDIT_WRITE = 'audit.write';
    public const string TWIG_EXTENSIONS = 'twig.extensions';
    public const string SCHEDULER = 'scheduler';
    public const string SEARCH_BACKEND = 'search.backend';
    public const string WORKFLOW_GUARD = 'workflow.guard';
    public const string NOTIFICATIONS = 'notifications';
    public const string REPORTS = 'reports';

    /** Capabilities this version of the CMS provides. */
    public const array AVAILABLE = [
        self::DATABASE, self::CONTENT_TYPES, self::CONTENT_READ, self::CONTENT_WRITE, self::BLOCKS, self::FIELDS,
        self::ROUTES_PUBLIC, self::ROUTES_API, self::ADMIN_PAGES, self::SETTINGS, self::USERS_READ, self::MAIL_SEND,
        self::FILESYSTEM_PRIVATE, self::AUDIT_WRITE, self::TWIG_EXTENSIONS, self::SCHEDULER, self::SEARCH_BACKEND, self::WORKFLOW_GUARD, self::NOTIFICATIONS, self::REPORTS,
    ];

    /** Documented capabilities that need features this version does not have yet (ADR-029). */
    public const array NOT_YET_AVAILABLE = ['http.outbound', 'audit.read'];

    private function __construct() {}
}
