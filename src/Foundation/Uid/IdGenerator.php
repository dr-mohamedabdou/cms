<?php

declare(strict_types=1);

namespace Cms\Foundation\Uid;

use Symfony\Component\Uid\Ulid;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

/**
 * Generates public identifiers (ADR-009).
 *
 *  - UUIDv7 for entities (stored as BINARY(16), time-ordered, never auto-increment).
 *  - ULID for request and correlation IDs (26 chars, sortable).
 */
final class IdGenerator
{
    public function uuid(): string
    {
        return (new UuidV7())->toRfc4122();
    }

    /** 16 raw bytes, for BINARY(16) columns. */
    public function uuidBytes(): string
    {
        return (new UuidV7())->toBinary();
    }

    public function ulid(): string
    {
        return (string) new Ulid();
    }

    public static function uuidToBytes(string $uuid): string
    {
        if (!Uuid::isValid($uuid)) {
            throw new \InvalidArgumentException('Invalid UUID.');
        }

        return Uuid::fromString($uuid)->toBinary();
    }

    public static function bytesToUuid(string $bytes): string
    {
        if (strlen($bytes) !== 16) {
            throw new \InvalidArgumentException('A binary UUID must be exactly 16 bytes.');
        }

        return Uuid::fromBinary($bytes)->toRfc4122();
    }
}
