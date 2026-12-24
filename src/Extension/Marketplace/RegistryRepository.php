<?php

declare(strict_types=1);

namespace Cms\Extension\Marketplace;

use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * The extension_registries table: the last accepted index of each registry.
 *
 * @internal
 */
final readonly class RegistryRepository
{
    public function __construct(private Connection $db) {}

    /**
     * @return array{serial: ?int, built_at: ?string, accepted_at: ?string, source: ?string, index_sha256: ?string, index_json: ?string, signature: ?string, last_attempt_at: ?string, last_error: ?string}|null
     */
    public function find(string $name): ?array
    {
        $row = $this->db->table('extension_registries')->where('name', $name)->first();
        if ($row === null) {
            return null;
        }
        return [
            'serial' => Row::nullableInt($row, 'serial'),
            'built_at' => Row::nullableString($row, 'built_at'),
            'accepted_at' => Row::nullableString($row, 'accepted_at'),
            'source' => Row::nullableString($row, 'source'),
            'index_sha256' => Row::nullableString($row, 'index_sha256'),
            'index_json' => Row::nullableString($row, 'index_json'),
            'signature' => Row::nullableString($row, 'signature'),
            'last_attempt_at' => Row::nullableString($row, 'last_attempt_at'),
            'last_error' => Row::nullableString($row, 'last_error'),
        ];
    }

    public function accept(string $name, RegistryIndex $index, string $json, string $signature, string $source, \DateTimeImmutable $now): void
    {
        $this->save($name, [
            'serial' => $index->serial,
            'built_at' => $index->builtAt,
            'accepted_at' => $now,
            'source' => $source,
            'index_sha256' => hash('sha256', $json),
            'index_json' => $json,
            'signature' => $signature,
            'last_attempt_at' => $now,
            'last_error' => null,
        ]);
    }

    public function attempt(string $name, \DateTimeImmutable $now, ?string $error): void
    {
        $this->save($name, ['last_attempt_at' => $now, 'last_error' => $error === null ? null : mb_substr($error, 0, 500)]);
    }

    /**
     * @param array<string, mixed> $values
     */
    private function save(string $name, array $values): void
    {
        $query = $this->db->table('extension_registries')->where('name', $name);
        if ($query->first() === null) {
            $this->db->table('extension_registries')->insert(['name' => $name] + $values);
        } else {
            $this->db->table('extension_registries')->where('name', $name)->update($values);
        }
    }
}
