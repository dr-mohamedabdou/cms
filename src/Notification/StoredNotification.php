<?php

declare(strict_types=1);

namespace Cms\Notification;

use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * A notification as stored for one recipient.
 */
final readonly class StoredNotification
{
    /**
     * @param array<string, string|int|float> $parameters
     */
    public function __construct(
        public string $uuid,
        public string $type,
        public string $level,
        public array $parameters,
        public ?string $link,
        public ?\DateTimeImmutable $readAt,
        public \DateTimeImmutable $createdAt,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $readAt = Row::nullableString($row, 'read_at');

        return new self(
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'type'),
            Row::string($row, 'level'),
            NotificationRepository::parameters(Row::string($row, 'data')),
            Row::nullableString($row, 'link'),
            $readAt === null ? null : new \DateTimeImmutable($readAt, new \DateTimeZone('UTC')),
            new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')),
        );
    }

    public function isRead(): bool
    {
        return $this->readAt !== null;
    }

    /** Translation key of the message. */
    public function messageKey(): string
    {
        // A plugin's notification "plugin.{slug}.{key}" ("_" for "-" in the
        // slug) is translated from the plugin's catalog (ADR-035).
        if (preg_match('/^plugin\.([a-z][a-z0-9]*(?:_[a-z0-9]+)*)\.([a-z0-9_.]+)$/D', $this->type, $m) === 1) {
            return str_replace('_', '-', $m[1]) . '.notification.' . $m[2];
        }

        return 'notification.' . $this->type;
    }
}
