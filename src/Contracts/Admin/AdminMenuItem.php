<?php

declare(strict_types=1);

namespace Cms\Contracts\Admin;

/**
 * One entry of the admin navigation. It is shown only to users who hold its
 * permission ("authenticated" shows it to every signed-in user).
 */
final readonly class AdminMenuItem
{
    public const string SECTION_MAIN = 'main';
    public const string SECTION_CONTENT = 'content';
    public const string SECTION_APPEARANCE = 'appearance';
    public const string SECTION_REPORTS = 'reports';
    public const string SECTION_USERS = 'users';
    public const string SECTION_SETTINGS = 'settings';
    public const string SECTION_SYSTEM = 'system';

    /**
     * @param string $id unique, e.g. "core.users" or "acme-events.events"
     * @param string $labelKey translation key of the link text
     * @param string $path site-relative path, e.g. "/admin/users"
     * @param string $section a SECTION_* constant or an extension's own section key
     * @param list<string> $activePrefixes extra path prefixes that mark this item current
     */
    public function __construct(
        public string $id,
        public string $labelKey,
        public string $path,
        public string $permission,
        public string $section = self::SECTION_MAIN,
        public int $order = 100,
        public array $activePrefixes = [],
    ) {
        if (preg_match('/^[a-z0-9][a-z0-9_.-]{0,95}$/D', $id) !== 1) {
            throw new \InvalidArgumentException(sprintf('Admin menu id "%s" must be lowercase letters, digits, dots, hyphens and underscores.', $id));
        }
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $section) !== 1) {
            throw new \InvalidArgumentException(sprintf('Admin menu section "%s" must be a lowercase key.', $section));
        }
        if (preg_match('#^/[a-z0-9/_-]*$#D', $path) !== 1) {
            throw new \InvalidArgumentException(sprintf('Admin menu path "%s" must be a site-relative path.', $path));
        }
    }
}
