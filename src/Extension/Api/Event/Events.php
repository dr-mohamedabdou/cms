<?php

declare(strict_types=1);

namespace Cms\Extension\Api\Event;

/**
 * Public events available in this version (PLUGIN_DEVELOPMENT.md §5).
 *
 * @api
 */
final class Events
{
    /** uuid, type, language, status, revision */
    public const string CONTENT_SAVED = 'content.item.saved';
    /** uuid, type, language, transition, from, to */
    public const string CONTENT_TRANSITIONED = 'content.item.transitioned';
    /** uuid, type, language, transition, state: a transition guard held the step (ADR-035) */
    public const string CONTENT_TRANSITION_HELD = 'content.item.transition_held';
    /** uuid, type, language */
    public const string CONTENT_PUBLISHED = 'content.item.published';
    /** uuid, type, language */
    public const string CONTENT_UNPUBLISHED = 'content.item.unpublished';
    /** uuid, type, language */
    public const string CONTENT_DELETED = 'content.item.deleted';
    /** uuid, type, language */
    public const string CONTENT_RESTORED = 'content.item.restored';
    /** uuid, kind, mime */
    public const string MEDIA_UPLOADED = 'media.uploaded';
    /** uuid */
    public const string MEDIA_DELETED = 'media.deleted';
    /** uuid */
    public const string USER_LOGIN = 'user.login';
    /** namespace, keys */
    public const string SETTINGS_CHANGED = 'settings.changed';
    /** slug */
    public const string EXTENSION_ACTIVATED = 'extension.activated';
    /** slug */
    public const string EXTENSION_DEACTIVATED = 'extension.deactivated';

    public const array ALL = [
        self::CONTENT_SAVED, self::CONTENT_TRANSITIONED, self::CONTENT_TRANSITION_HELD, self::CONTENT_PUBLISHED, self::CONTENT_UNPUBLISHED,
        self::CONTENT_DELETED, self::CONTENT_RESTORED, self::MEDIA_UPLOADED, self::MEDIA_DELETED, self::USER_LOGIN,
        self::SETTINGS_CHANGED, self::EXTENSION_ACTIVATED, self::EXTENSION_DEACTIVATED,
    ];

    private function __construct() {}
}
