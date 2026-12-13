<?php

declare(strict_types=1);

namespace Cms\Backup\Format;

/**
 * The .cmsbak stream (ADR-030).
 *
 * File: MAGIC, one JSON header line, then frames. A frame is a 4-byte
 * big-endian length and that many bytes: a deflate-compressed block of the
 * record stream, sealed with crypto_secretstream when the backup is
 * encrypted (the last frame carries the FINAL tag).
 *
 * Record stream: records of [1-byte kind][4-byte big-endian length][payload].
 * The last record is the trailer (kind T): JSON with the number of records
 * before it and the SHA-256 of their bytes. Nothing may follow it.
 *
 * @internal
 */
final class BackupFormat
{
    public const string MAGIC = "CMSBAK\x001\n";
    public const int VERSION = 1;
    public const int BLOCK_SIZE = 1024 * 1024;
    /** Upper bound for one frame and one record, to refuse absurd lengths before allocating. */
    public const int MAX_FRAME = 8 * 1024 * 1024;

    public const string MANIFEST = 'M';
    public const string SCHEMA = 'S';
    public const string ROWS = 'R';
    public const string FILE = 'F';
    public const string DATA = 'D';
    public const string FILE_END = 'E';
    public const string TRAILER = 'T';

    public const array KINDS = [self::MANIFEST, self::SCHEMA, self::ROWS, self::FILE, self::DATA, self::FILE_END, self::TRAILER];

    private function __construct() {}

    /**
     * Stretches a passphrase into a secretstream key (Argon2id).
     */
    public static function key(#[\SensitiveParameter] string $passphrase, string $salt, int $ops, int $mem): string
    {
        return sodium_crypto_pwhash(SODIUM_CRYPTO_SECRETSTREAM_XCHACHA20POLY1305_KEYBYTES, $passphrase, $salt, $ops, $mem, SODIUM_CRYPTO_PWHASH_ALG_ARGON2ID13);
    }
}
