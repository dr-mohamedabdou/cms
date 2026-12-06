<?php

declare(strict_types=1);

namespace Cms\Notification;

use Cms\Contracts\Notification\Notification;
use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;
use Psr\Clock\ClockInterface;

/**
 * Storage for {prefix}notifications. Every query is scoped to one recipient.
 *
 * @internal
 */
final readonly class NotificationRepository
{
    public const string TABLE = 'notifications';

    public function __construct(private Connection $db, private IdGenerator $ids, private ClockInterface $clock) {}

    public function insert(int $userId, Notification $notification): void
    {
        $this->db->table(self::TABLE)->insert([
            'uuid' => $this->ids->uuidBytes(),
            'user_id' => $userId,
            'type' => $notification->type,
            'level' => $notification->level,
            'data' => json_encode($notification->parameters, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_FORCE_OBJECT),
            'link' => $notification->link,
            'created_at' => $this->clock->now(),
        ]);
    }

    public function unreadCount(int $userId): int
    {
        return $this->db->table(self::TABLE)->where('user_id', $userId)->whereNull('read_at')->count();
    }

    public function count(int $userId): int
    {
        return $this->db->table(self::TABLE)->where('user_id', $userId)->count();
    }

    /**
     * Newest first.
     *
     * @return list<StoredNotification>
     */
    public function page(int $userId, int $limit, int $offset): array
    {
        $rows = $this->db->table(self::TABLE)->where('user_id', $userId)->orderBy('id', 'desc')->limit($limit)->offset($offset)->get();

        return array_map(StoredNotification::fromRow(...), $rows);
    }

    /**
     * @return bool whether a notification of this user was marked
     */
    public function markRead(int $userId, string $uuid): bool
    {
        return $this->db->table(self::TABLE)
            ->where('user_id', $userId)
            ->where('uuid', IdGenerator::uuidToBytes($uuid))
            ->whereNull('read_at')
            ->update(['read_at' => $this->clock->now()]) > 0;
    }

    public function markAllRead(int $userId): int
    {
        return $this->db->table(self::TABLE)->where('user_id', $userId)->whereNull('read_at')->update(['read_at' => $this->clock->now()]);
    }

    /**
     * Deletes read notifications older than the cutoff (for the Phase 11 scheduler).
     */
    public function pruneRead(\DateTimeImmutable $before): int
    {
        return $this->db->table(self::TABLE)->whereNotNull('read_at')->where('created_at', '<', $before)->delete();
    }

    /**
     * @return array<mixed>
     */
    public static function decode(string $json): array
    {
        $data = json_decode($json, true);

        return is_array($data) ? $data : [];
    }

    /**
     * @return array<string, string|int|float>
     */
    public static function parameters(string $json): array
    {
        $parameters = [];
        foreach (self::decode($json) as $name => $value) {
            if (is_string($name) && (is_string($value) || is_int($value) || is_float($value))) {
                $parameters[$name] = $value;
            }
        }

        return $parameters;
    }
}
