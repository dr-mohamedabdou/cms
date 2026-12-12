<?php

declare(strict_types=1);

namespace Cms\Api\Token;

use Cms\Database\Connection;
use Cms\Foundation\Uid\IdGenerator;

/**
 * The api_tokens table.
 *
 * @internal
 */
final readonly class ApiTokenRepository
{
    private const array COLUMNS = ['id', 'uuid', 'user_id', 'name', 'token_prefix', 'scopes', 'allowed_ips', 'last_used_at', 'expires_at', 'revoked_at', 'created_at'];

    public function __construct(private Connection $db) {}

    public function findByHash(string $hash): ?ApiToken
    {
        $row = $this->db->table('api_tokens')->select(...self::COLUMNS)->where('token_hash', $hash)->first();

        return $row === null ? null : ApiToken::fromRow($row);
    }

    public function findForUser(int $userId, string $uuid): ?ApiToken
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('api_tokens')->select(...self::COLUMNS)->where('uuid', IdGenerator::uuidToBytes($uuid))->where('user_id', $userId)->first();

        return $row === null ? null : ApiToken::fromRow($row);
    }

    /**
     * @return list<ApiToken> newest first
     */
    public function forUser(int $userId): array
    {
        $rows = $this->db->table('api_tokens')->select(...self::COLUMNS)->where('user_id', $userId)->orderBy('created_at', 'DESC')->orderBy('id', 'DESC')->limit(200)->get();

        return array_map(ApiToken::fromRow(...), $rows);
    }

    public function countActive(int $userId, \DateTimeImmutable $now): int
    {
        $count = 0;
        foreach ($this->forUser($userId) as $token) {
            $count += $token->isActive($now) ? 1 : 0;
        }

        return $count;
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insert(array $values): int
    {
        return (int) $this->db->table('api_tokens')->insertGetId($values);
    }

    public function revoke(int $id, \DateTimeImmutable $now): void
    {
        $this->db->table('api_tokens')->where('id', $id)->whereNull('revoked_at')->update(['revoked_at' => $now]);
    }

    public function revokeAllForUser(int $userId, \DateTimeImmutable $now): int
    {
        return $this->db->table('api_tokens')->where('user_id', $userId)->whereNull('revoked_at')->update(['revoked_at' => $now]);
    }

    public function touch(int $id, \DateTimeImmutable $now): void
    {
        $this->db->table('api_tokens')->where('id', $id)->update(['last_used_at' => $now]);
    }
}
