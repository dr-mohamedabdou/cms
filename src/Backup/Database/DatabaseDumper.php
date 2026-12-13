<?php

declare(strict_types=1);

namespace Cms\Backup\Database;

use Cms\Backup\Format\BackupFormat;
use Cms\Backup\Format\BackupWriter;
use Cms\Database\Connection;

/**
 * Writes every table of this site (its prefix) to a backup: the table
 * definition with the prefix replaced by a placeholder, then the rows as
 * JSON in chunks, read with an unbuffered query so memory stays flat.
 *
 * @internal
 */
final readonly class DatabaseDumper
{
    /** Tables never backed up: short-lived data, and the backup list itself. */
    public const array EXCLUDED = ['rate_limits', 'backups', 'update_history', 'management_nonces', 'management_pairing_codes', 'api_idempotency_keys'];
    public const string PLACEHOLDER = '{{prefix}}';
    private const int CHUNK_BYTES = 512 * 1024;
    private const array BINARY_TYPES = ['binary', 'varbinary', 'tinyblob', 'blob', 'mediumblob', 'longblob'];

    public function __construct(private Connection $db) {}

    /**
     * @return list<string> table names without the prefix, sorted
     */
    public function tables(): array
    {
        $prefix = $this->db->prefix();
        $rows = $this->db->select(
            "SELECT TABLE_NAME AS name FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_TYPE = 'BASE TABLE' AND TABLE_NAME LIKE ?",
            [str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix) . '%'],
        );
        $tables = [];
        foreach ($rows as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $base = substr($name, strlen($prefix));
            if ($base !== '' && preg_match('/^[A-Za-z0-9_]+$/D', $base) === 1 && !in_array($base, self::EXCLUDED, true)) {
                $tables[] = $base;
            }
        }
        sort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * @return array{tables: int, rows: int}
     */
    public function dump(BackupWriter $writer): array
    {
        $tables = $this->tables();
        $rows = 0;
        foreach ($tables as $table) {
            $columns = $this->columns($table);
            $writer->json(BackupFormat::SCHEMA, [
                'table' => $table,
                'create' => $this->createStatement($table, $tables),
                'columns' => array_keys($columns),
                'binary' => array_keys(array_filter(array_values($columns))),
            ]);
            $rows += $this->dumpRows($writer, $table, $columns);
        }

        return ['tables' => count($tables), 'rows' => $rows];
    }

    /**
     * @param list<string> $tables every table in the backup
     */
    private function createStatement(string $table, array $tables): string
    {
        $row = $this->db->selectOne('SHOW CREATE TABLE ' . $this->db->quoteTable($table));
        $sql = is_array($row) ? array_values($row)[1] ?? null : null;
        if (!is_string($sql)) {
            throw new \RuntimeException(sprintf('The definition of table "%s" cannot be read.', $table));
        }
        $prefix = $this->db->prefix();
        $map = [];
        foreach ($tables as $name) {
            $map['`' . $prefix . $name . '`'] = '`' . self::PLACEHOLDER . $name . '`';
        }

        return strtr($sql, $map);
    }

    /**
     * @return array<string, bool> dumped column => holds binary data
     */
    private function columns(string $table): array
    {
        $rows = $this->db->select(
            'SELECT COLUMN_NAME AS name, DATA_TYPE AS type, EXTRA AS extra FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? ORDER BY ORDINAL_POSITION',
            [$this->db->tableName($table)],
        );
        $columns = [];
        foreach ($rows as $row) {
            $name = is_string($row['name'] ?? null) ? $row['name'] : '';
            $extra = is_string($row['extra'] ?? null) ? strtolower($row['extra']) : '';
            if ($name === '' || str_contains($extra, 'generated')) {
                continue;
            }
            $columns[$name] = in_array(strtolower(is_string($row['type'] ?? null) ? $row['type'] : ''), self::BINARY_TYPES, true);
        }

        return $columns;
    }

    /**
     * @param array<string, bool> $columns
     */
    private function dumpRows(BackupWriter $writer, string $table, array $columns): int
    {
        $pdo = $this->db->pdo();
        $attribute = self::bufferedAttribute();
        $pdo->setAttribute($attribute, false);
        $count = 0;
        try {
            $list = implode(', ', array_map(static fn(string $column): string => '`' . str_replace('`', '``', $column) . '`', array_keys($columns)));
            $statement = $pdo->query('SELECT ' . $list . ' FROM ' . $this->db->quoteTable($table));
            if ($statement === false) {
                throw new \RuntimeException(sprintf('Table "%s" cannot be read.', $table));
            }
            $binary = array_values($columns);
            $chunk = '';
            while (($row = $statement->fetch(\PDO::FETCH_NUM)) !== false) {
                if (!is_array($row)) {
                    break;
                }
                foreach ($row as $i => $value) {
                    if (($binary[$i] ?? false) && is_string($value)) {
                        $row[$i] = base64_encode($value);
                    }
                }
                $chunk .= json_encode($row, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION) . "\n";
                $count++;
                if (strlen($chunk) >= self::CHUNK_BYTES) {
                    $writer->record(BackupFormat::ROWS, $chunk);
                    $chunk = '';
                }
            }
            $statement->closeCursor();
            if ($chunk !== '') {
                $writer->record(BackupFormat::ROWS, $chunk);
            }
        } finally {
            $pdo->setAttribute($attribute, true);
        }

        return $count;
    }

    private static function bufferedAttribute(): int
    {
        $name = 'Pdo\Mysql::ATTR_USE_BUFFERED_QUERY';
        $value = defined($name) ? constant($name) : constant('PDO::MYSQL_ATTR_USE_BUFFERED_QUERY');

        return is_int($value) ? $value : 1000;
    }
}
