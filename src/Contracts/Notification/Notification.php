<?php

declare(strict_types=1);

namespace Cms\Contracts\Notification;

/**
 * A message for users of the administration. The text is the translation
 * "notification.{type}" formatted with the parameters, so each recipient reads
 * it in their own language.
 */
final readonly class Notification
{
    public const string INFO = 'info';
    public const string SUCCESS = 'success';
    public const string WARNING = 'warning';
    public const string DANGER = 'danger';

    /**
     * @param string $type e.g. "auth.account_locked" (letters, digits, dots, underscores)
     * @param array<string, string|int|float> $parameters message parameters; never secrets
     * @param string|null $link site-relative path to act on the notification
     */
    public function __construct(
        public string $type,
        public string $level = self::INFO,
        public array $parameters = [],
        public ?string $link = null,
    ) {
        if (preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/D', $type) !== 1 || strlen($type) > 96) {
            throw new \InvalidArgumentException('Invalid notification type.');
        }
        if (!in_array($level, [self::INFO, self::SUCCESS, self::WARNING, self::DANGER], true)) {
            throw new \InvalidArgumentException('Invalid notification level.');
        }
        if ($link !== null && preg_match('#^/(?![/\\\\])[^\s\\\\]{0,500}$#D', $link) !== 1) {
            throw new \InvalidArgumentException('A notification link must be a site-relative path.');
        }
    }
}
