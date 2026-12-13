<?php

declare(strict_types=1);

namespace Cms\Auth\Token;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;

/**
 * Single-use 256-bit tokens for password resets and invitations. Only the
 * SHA-256 of a token is stored (SECURITY.md §4).
 *
 * @internal
 */
final readonly class UserTokens
{
    public const string TABLE = 'user_tokens';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    /**
     * Issues a token and revokes the user's earlier unused tokens of that type.
     */
    public function issue(int $userId, TokenType $type): string
    {
        $token = bin2hex(random_bytes(32));
        $now = $this->clock->now()->setTimezone(new \DateTimeZone('UTC'));
        $this->db->table(self::TABLE)->where('user_id', $userId)->where('type', $type->value)->whereNull('used_at')->delete();
        $this->db->table(self::TABLE)->insert([
            'user_id' => $userId,
            'type' => $type->value,
            'token_hash' => self::hash($token),
            'expires_at' => $now->modify(sprintf('+%d seconds', $type->lifetimeSeconds()))->format('Y-m-d H:i:s.u'),
            'created_at' => $now->format('Y-m-d H:i:s.u'),
        ]);

        return $token;
    }

    /**
     * @return int|null the user ID for a valid, unused, unexpired token
     */
    public function peek(string $token, TokenType $type): ?int
    {
        $row = $this->find($token, $type);

        return $row === null ? null : Row::int($row, 'user_id');
    }

    /**
     * Marks the token used. Returns the user ID, or null when it was not valid
     * (or another request used it first).
     */
    public function consume(string $token, TokenType $type): ?int
    {
        $row = $this->find($token, $type);
        if ($row === null) {
            return null;
        }
        $used = $this->db->table(self::TABLE)->where('id', Row::int($row, 'id'))->whereNull('used_at')
            ->update(['used_at' => $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u')]);

        return $used === 1 ? Row::int($row, 'user_id') : null;
    }

    public function revokeAll(int $userId, TokenType $type): void
    {
        $this->db->table(self::TABLE)->where('user_id', $userId)->where('type', $type->value)->whereNull('used_at')->delete();
    }

    /**
     * Deletes tokens that expired or were used before the cutoff (for the
     * daily retention task, ADR-030).
     */
    public function prune(\DateTimeImmutable $before): int
    {
        $cutoff = $before->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
        $expired = $this->db->table(self::TABLE)->where('expires_at', '<', $cutoff)->delete();

        return $expired + $this->db->table(self::TABLE)->whereNotNull('used_at')->where('used_at', '<', $cutoff)->delete();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function find(string $token, TokenType $type): ?array
    {
        if (preg_match('/^[a-f0-9]{64}$/D', $token) !== 1) {
            return null;
        }

        return $this->db->table(self::TABLE)
            ->where('token_hash', self::hash($token))
            ->where('type', $type->value)
            ->whereNull('used_at')
            ->where('expires_at', '>', $this->clock->now()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'))
            ->first();
    }

    private static function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
