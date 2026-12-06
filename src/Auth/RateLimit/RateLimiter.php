<?php

declare(strict_types=1);

namespace Cms\Auth\RateLimit;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Fixed-window counters in the rate_limits table, so limits hold across
 * processes on shared hosting without Redis (ADR-023). Keys are hashed, so
 * the table holds no email addresses or IPs.
 */
final readonly class RateLimiter
{
    public const string TABLE = 'rate_limits';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * Whether the key has used up its attempts for the current window.
     */
    public function tooManyAttempts(string $key, int $maxAttempts): bool
    {
        $row = $this->db->table(self::TABLE)->where('key', self::hashKey($key))->first();
        if ($row === null || $this->expired($row)) {
            return false;
        }

        return Row::int($row, 'hits') >= $maxAttempts;
    }

    /**
     * Counts one attempt and returns the number of attempts in the window.
     */
    public function hit(string $key, int $decaySeconds): int
    {
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $resetAt = $now->modify(sprintf('+%d seconds', $decaySeconds))->format('Y-m-d H:i:s.u');
        $table = $this->db->quoteTable(self::TABLE);
        // One atomic statement: restart the window when it has expired, otherwise count.
        $this->db->statement(
            "INSERT INTO {$table} (`key`, hits, reset_at) VALUES (?, 1, ?)
             ON DUPLICATE KEY UPDATE
               hits = IF(reset_at <= ?, 1, hits + 1),
               reset_at = IF(reset_at <= ?, VALUES(reset_at), reset_at)",
            [self::hashKey($key), $resetAt, $now->format('Y-m-d H:i:s.u'), $now->format('Y-m-d H:i:s.u')],
        );

        return Row::scalarInt($this->db->table(self::TABLE)->where('key', self::hashKey($key))->value('hits'));
    }

    /**
     * Seconds until the key's window resets (0 when there is none).
     */
    public function availableIn(string $key): int
    {
        $resetAt = $this->db->table(self::TABLE)->where('key', self::hashKey($key))->value('reset_at');
        if (!is_string($resetAt)) {
            return 0;
        }
        $seconds = (new \DateTimeImmutable($resetAt, new \DateTimeZone('UTC')))->getTimestamp() - $this->clock->now()->getTimestamp();

        return max(0, $seconds);
    }

    public function clear(string $key): void
    {
        $this->db->table(self::TABLE)->where('key', self::hashKey($key))->delete();
    }

    public function prune(): int
    {
        return $this->db->table(self::TABLE)->where('reset_at', '<', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'))->delete();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function expired(array $row): bool
    {
        return (new \DateTimeImmutable(Row::string($row, 'reset_at'), new \DateTimeZone('UTC')))->getTimestamp() <= $this->clock->now()->getTimestamp();
    }

    private static function hashKey(string $key): string
    {
        [$scope] = explode(':', $key, 2);

        return substr($scope, 0, 32) . ':' . hash('sha256', $key);
    }
}
