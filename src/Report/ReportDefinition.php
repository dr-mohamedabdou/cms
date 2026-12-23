<?php

declare(strict_types=1);

namespace Cms\Report;

use Cms\Contracts\Report\ReportInterface;

/**
 * A report the site offers: its key (the URL segment), title, permission and
 * how to build it. A plugin report's key is "{slug}-{key}" (the slug with underscores).
 *
 * @internal
 */
final readonly class ReportDefinition
{
    public const string KEY = '/^[a-z][a-z0-9_]{0,47}(-[a-z][a-z0-9_]{0,47})?$/D';

    /**
     * @param \Closure(): ReportInterface $factory
     * @param string|null $plugin the plugin's slug, or null for the core
     * @param string|null $exportPermission an extra permission (with sudo) needed to export
     */
    public function __construct(
        public string $key,
        public string $title,
        public string $permission,
        public \Closure $factory,
        public ?string $plugin = null,
        public int $order = 100,
        public ?string $exportPermission = null,
    ) {
        if (preg_match(self::KEY, $key) !== 1) {
            throw new \InvalidArgumentException(sprintf('Invalid report key "%s".', $key));
        }
    }
}
