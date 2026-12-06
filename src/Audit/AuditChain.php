<?php

declare(strict_types=1);

namespace Cms\Audit;

/**
 * Hash chain for audit entries: hash = SHA-256(prev_hash ‖ canonical JSON of the row).
 */
final class AuditChain
{
    public const string GENESIS = "\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0\0";

    /** Fields covered by the hash, in canonical order. */
    public const array FIELDS = ['uuid', 'occurred_at', 'actor_type', 'actor_id', 'actor_label', 'action', 'subject_type', 'subject_id', 'ip', 'user_agent', 'request_id', 'context'];

    private function __construct() {}

    /**
     * @param array<string, mixed> $row values as stored (binary uuid/ip are hex-encoded here)
     */
    public static function hash(string $previous, array $row): string
    {
        $canonical = [];
        foreach (self::FIELDS as $field) {
            $value = $row[$field] ?? null;
            $canonical[$field] = match ($field) {
                'uuid', 'ip' => is_string($value) ? bin2hex($value) : null,
                'context' => is_string($value) ? self::canonicalJson($value) : null,
                default => is_scalar($value) ? (string) $value : null,
            };
        }

        return hash('sha256', $previous . json_encode($canonical, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), true);
    }

    /**
     * Re-encodes JSON with sorted keys, so the database's own JSON formatting
     * (MariaDB keeps text, MySQL normalizes) does not change the hash.
     */
    public static function canonicalJson(string $json): string
    {
        return json_encode(self::sortKeys(json_decode($json, true, 64, JSON_THROW_ON_ERROR)), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private static function sortKeys(mixed $value): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        if (!array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map(self::sortKeys(...), $value);
    }
}
