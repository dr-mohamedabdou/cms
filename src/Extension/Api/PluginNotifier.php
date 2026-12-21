<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Notifies users of the administration (capability notifications, ADR-035).
 * The text is the plugin's translation "{slug}.notification.{key}" with the
 * parameters, in each recipient's language. The plugin never sees a
 * recipient's e-mail address: the core sends the e-mail.
 *
 * @api
 */
interface PluginNotifier
{
    public const string INFO = 'info';
    public const string SUCCESS = 'success';
    public const string WARNING = 'warning';
    public const string DANGER = 'danger';

    /**
     * Notifies an active user, also by e-mail when $email is true (a failed
     * e-mail is logged, not thrown). Returns false when there is no such
     * active user.
     *
     * @param string $key lower-case letters, digits and "_", dot-separated
     * @param array<string, string|int|float> $parameters message parameters; never secrets
     * @param string|null $link site-relative path, e.g. "/admin/ext/{slug}/queue"
     * @param 'info'|'success'|'warning'|'danger' $level
     */
    public function notify(string $userUuid, string $key, array $parameters = [], ?string $link = null, bool $email = false, string $level = self::INFO): bool;
}
