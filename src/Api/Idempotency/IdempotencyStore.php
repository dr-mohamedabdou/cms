<?php

declare(strict_types=1);

namespace Cms\Api\Idempotency;

use Cms\Database\Connection;
use Cms\Database\Row;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Stored first responses of content API writes sent with an Idempotency-Key
 * (ADR-031). A key belongs to one token; its record lives for 24 hours.
 *
 * begin() claims the key with a unique insert, so of two simultaneous
 * requests only one runs. A claim left by a request that died is taken over
 * after STALE_AFTER seconds.
 *
 * @internal
 */
final readonly class IdempotencyStore
{
    public const int LIFETIME = 86400;
    public const int STALE_AFTER = 300;
    /** Larger responses are not kept; a repeat then runs as a new request would be refused. */
    public const int MAX_BODY = 1048576;
    /** Response headers a replay repeats. */
    public const array HEADERS = ['Content-Type', 'Content-Language', 'Content-Location', 'Location', 'ETag', 'Last-Modified'];

    private const string TABLE = 'api_idempotency_keys';

    public function __construct(private Connection $db, private ClockInterface $clock) {}

    public function begin(int $tokenId, string $key, string $requestHash): IdempotencyRecord
    {
        $keyHash = hash('sha256', $key);
        for ($attempt = 0; $attempt < 3; ++$attempt) {
            $now = $this->clock->now();
            try {
                $id = (int) $this->db->table(self::TABLE)->insertGetId([
                    'token_id' => $tokenId,
                    'key_hash' => $keyHash,
                    'request_hash' => $requestHash,
                    'created_at' => $now,
                    'expires_at' => $now->modify('+' . self::LIFETIME . ' seconds'),
                ]);

                return new IdempotencyRecord(IdempotencyOutcome::Started, $id);
            } catch (\PDOException $e) {
                if ($e->getCode() !== '23000') {
                    throw $e;
                }
            }

            $row = $this->db->table(self::TABLE)
                ->select('id', 'request_hash', 'response_status', 'response_headers', 'response_body', 'created_at', 'expires_at')
                ->where('token_id', $tokenId)->where('key_hash', $keyHash)->first();
            if ($row === null) {
                continue; // Removed meanwhile: claim it again.
            }
            $id = Row::int($row, 'id');
            $status = Row::nullableInt($row, 'response_status');
            $expired = new \DateTimeImmutable(Row::string($row, 'expires_at'), new \DateTimeZone('UTC')) <= $now;
            $stale = $status === null && new \DateTimeImmutable(Row::string($row, 'created_at'), new \DateTimeZone('UTC')) <= $now->modify('-' . self::STALE_AFTER . ' seconds');
            if ($expired || $stale) {
                $this->forget($id);

                continue;
            }
            if (!hash_equals(Row::string($row, 'request_hash'), $requestHash)) {
                return new IdempotencyRecord(IdempotencyOutcome::Mismatch, $id);
            }
            if ($status === null) {
                return new IdempotencyRecord(IdempotencyOutcome::InFlight, $id);
            }

            return new IdempotencyRecord(IdempotencyOutcome::Replay, $id, $status, self::headers(Row::nullableString($row, 'response_headers')), Row::nullableString($row, 'response_body') ?? '');
        }

        return new IdempotencyRecord(IdempotencyOutcome::InFlight, 0);
    }

    /**
     * Keeps the response for replays. One too large to keep releases the key.
     */
    public function complete(int $id, ResponseInterface $response): void
    {
        $body = $response->getBody();
        $size = $body->getSize();
        if ($size === null || $size > self::MAX_BODY) {
            $this->forget($id);

            return;
        }
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $contents = $body->getContents();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $headers = [];
        foreach (self::HEADERS as $name) {
            if ($response->hasHeader($name)) {
                $headers[$name] = $response->getHeaderLine($name);
            }
        }
        $this->db->table(self::TABLE)->where('id', $id)->update([
            'response_status' => $response->getStatusCode(),
            'response_headers' => json_encode($headers, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
            'response_body' => $contents,
        ]);
    }

    /** Releases the key, so the request can be sent again (after a server error). */
    public function forget(int $id): void
    {
        $this->db->table(self::TABLE)->where('id', $id)->delete();
    }

    public function prune(\DateTimeImmutable $now): int
    {
        return $this->db->table(self::TABLE)->where('expires_at', '<', $now)->delete();
    }

    /**
     * @return array<string, string>
     */
    private static function headers(?string $json): array
    {
        $decoded = $json === null ? null : json_decode($json, true);
        $headers = [];
        foreach (is_array($decoded) ? $decoded : [] as $name => $value) {
            if (is_string($name) && is_string($value) && in_array($name, self::HEADERS, true)) {
                $headers[$name] = $value;
            }
        }

        return $headers;
    }
}
