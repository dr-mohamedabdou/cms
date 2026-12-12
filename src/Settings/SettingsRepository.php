<?php

declare(strict_types=1);

namespace Cms\Settings;

use Cms\Database\Connection;
use Cms\Database\Row;

/**
 * Storage for {prefix}settings. Values are JSON documents.
 *
 * @internal
 */
final readonly class SettingsRepository
{
    public const string TABLE = 'settings';

    public function __construct(private Connection $connection) {}

    /**
     * @return array<string, mixed> "namespace.key" => decoded value
     */
    public function autoloaded(): array
    {
        return $this->decodeRows($this->connection->table(self::TABLE)->select('namespace', 'key', 'value')->where('autoload', true)->get());
    }

    /**
     * @return array{found: bool, value: mixed}
     */
    public function find(string $namespace, string $key): array
    {
        $raw = $this->connection->table(self::TABLE)->where('namespace', $namespace)->where('key', $key)->value('value');
        if ($raw === null) {
            return ['found' => false, 'value' => null];
        }

        return ['found' => true, 'value' => self::decode($raw)];
    }

    public function save(string $namespace, string $key, mixed $value, bool $autoload, \DateTimeImmutable $now): void
    {
        $json = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
        $this->connection->transaction(function (Connection $db) use ($namespace, $key, $json, $autoload, $now): void {
            $exists = $db->table(self::TABLE)->select('id')->where('namespace', $namespace)->where('key', $key)->lockForUpdate()->first() !== null;
            $values = ['value' => $json, 'autoload' => $autoload, 'updated_at' => $now];
            if ($exists) {
                $db->table(self::TABLE)->where('namespace', $namespace)->where('key', $key)->update($values);
            } else {
                $db->table(self::TABLE)->insert(['namespace' => $namespace, 'key' => $key] + $values);
            }
        });
    }

    /** Deletes every stored value of a namespace (used when a plugin is uninstalled). */
    public function deleteNamespace(string $namespace): int
    {
        return $this->connection->table(self::TABLE)->where('namespace', $namespace)->delete();
    }

    /**
     * @param list<array<string, mixed>> $rows
     *
     * @return array<string, mixed>
     */
    private function decodeRows(array $rows): array
    {
        $values = [];
        foreach ($rows as $row) {
            $values[Row::string($row, 'namespace') . '.' . Row::string($row, 'key')] = self::decode($row['value'] ?? null);
        }

        return $values;
    }

    private static function decode(mixed $raw): mixed
    {
        if (!is_string($raw)) {
            throw new \UnexpectedValueException('Setting value is not JSON text.');
        }

        return json_decode($raw, true, 64, JSON_THROW_ON_ERROR);
    }
}
