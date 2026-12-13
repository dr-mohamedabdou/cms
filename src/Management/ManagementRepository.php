<?php

declare(strict_types=1);

namespace Cms\Management;

use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;

/**
 * Peers, request nonces and pairing codes.
 *
 * @internal
 */
final readonly class ManagementRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @param array<string, mixed> $values
     */
    public function insertPeer(array $values): void
    {
        $this->db->table('management_peers')->insert($values);
    }

    /**
     * @param array<string, mixed> $values
     */
    public function updatePeer(int $id, array $values): void
    {
        $this->db->table('management_peers')->where('id', $id)->update($values);
    }

    public function peer(string $uuid): ?Peer
    {
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid) !== 1) {
            return null;
        }
        $row = $this->db->table('management_peers')->where('uuid', IdGenerator::uuidToBytes($uuid))->first();

        return $row === null ? null : self::hydrate($row);
    }

    /** The active peer that signs with $keyId, if any. */
    public function activeByKeyId(string $keyId): ?Peer
    {
        $row = $this->db->table('management_peers')->where('key_id', $keyId)->where('status', Peer::ACTIVE)->first();

        return $row === null ? null : self::hydrate($row);
    }

    public function hasActivePeer(): bool
    {
        return $this->db->table('management_peers')->where('status', Peer::ACTIVE)->exists();
    }

    /**
     * Pending and active peers, newest first.
     *
     * @return list<Peer>
     */
    public function current(): array
    {
        return array_map(self::hydrate(...), $this->db->table('management_peers')->whereIn('status', [Peer::PENDING, Peer::ACTIVE])->orderBy('created_at', 'desc')->orderBy('id', 'desc')->get());
    }

    /**
     * Revoked peers, newest first.
     *
     * @return list<Peer>
     */
    public function revoked(int $limit = 20): array
    {
        return array_map(self::hydrate(...), $this->db->table('management_peers')->where('status', Peer::REVOKED)->orderBy('revoked_at', 'desc')->orderBy('id', 'desc')->limit($limit)->get());
    }

    public function nonceUsed(string $nonce): bool
    {
        return $this->db->table('management_nonces')->where('nonce', $nonce)->exists();
    }

    /**
     * Records a nonce. Returns false when it was already recorded (a replay
     * that raced the first check).
     */
    public function useNonce(string $nonce, int $peerId, \DateTimeImmutable $expiresAt): bool
    {
        try {
            $this->db->table('management_nonces')->insert(['nonce' => $nonce, 'peer_id' => $peerId, 'expires_at' => $expiresAt]);
        } catch (\PDOException $e) {
            if ($e->getCode() === '23000') {
                return false;
            }

            throw $e;
        }

        return true;
    }

    public function forgetNonces(int $peerId): void
    {
        $this->db->table('management_nonces')->where('peer_id', $peerId)->delete();
    }

    public function pruneNonces(\DateTimeImmutable $now): int
    {
        return $this->db->table('management_nonces')->where('expires_at', '<', $now)->delete();
    }

    /**
     * @param array<string, mixed> $values
     */
    public function insertCode(array $values): void
    {
        $this->db->table('management_pairing_codes')->insert($values);
    }

    /**
     * @return array{id: int, scopes: list<string>, mode: string, created_by: ?int}|null an unused, unexpired code
     */
    public function liveCode(string $hash, \DateTimeImmutable $now): ?array
    {
        $row = $this->db->table('management_pairing_codes')->where('code_hash', $hash)->whereNull('used_at')->where('expires_at', '>', $now)->first();
        if ($row === null) {
            return null;
        }
        $scopes = json_decode(Row::string($row, 'scopes'), true);

        return [
            'id' => Row::int($row, 'id'),
            'scopes' => Scopes::normalize(is_array($scopes) ? $scopes : []),
            'mode' => Row::string($row, 'mode'),
            'created_by' => Row::nullableInt($row, 'created_by'),
        ];
    }

    public function hasLiveCode(\DateTimeImmutable $now): bool
    {
        return $this->db->table('management_pairing_codes')->whereNull('used_at')->where('expires_at', '>', $now)->exists();
    }

    public function liveCodeExpiry(\DateTimeImmutable $now): ?\DateTimeImmutable
    {
        $value = $this->db->table('management_pairing_codes')->whereNull('used_at')->where('expires_at', '>', $now)->orderBy('expires_at', 'desc')->value('expires_at');

        return is_string($value) ? new \DateTimeImmutable($value, new \DateTimeZone('UTC')) : null;
    }

    /** Marks a code used. Returns false when another request used it first. */
    public function useCode(int $id, \DateTimeImmutable $now): bool
    {
        return $this->db->table('management_pairing_codes')->where('id', $id)->whereNull('used_at')->update(['used_at' => $now]) === 1;
    }

    /** Ends every code that is still usable (a new code replaces them). */
    public function withdrawCodes(\DateTimeImmutable $now): int
    {
        return $this->db->table('management_pairing_codes')->whereNull('used_at')->where('expires_at', '>', $now)->update(['expires_at' => $now]);
    }

    public function pruneCodes(\DateTimeImmutable $before): int
    {
        return $this->db->table('management_pairing_codes')->where('expires_at', '<', $before)->delete();
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function hydrate(array $row): Peer
    {
        $utc = new \DateTimeZone('UTC');
        $date = static fn(?string $value): ?\DateTimeImmutable => $value === null ? null : new \DateTimeImmutable($value, $utc);
        $scopes = json_decode(Row::string($row, 'scopes'), true);

        return new Peer(
            Row::int($row, 'id'),
            IdGenerator::bytesToUuid(Row::string($row, 'uuid')),
            Row::string($row, 'platform_id'),
            Row::string($row, 'name'),
            Row::nullableString($row, 'base_url'),
            Row::string($row, 'public_key'),
            Row::string($row, 'key_id'),
            Scopes::normalize(is_array($scopes) ? $scopes : []),
            Row::string($row, 'mode'),
            Row::string($row, 'status'),
            new \DateTimeImmutable(Row::string($row, 'created_at'), $utc),
            $date(Row::nullableString($row, 'paired_at')),
            $date(Row::nullableString($row, 'last_seen_at')),
        );
    }
}
