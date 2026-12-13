<?php

declare(strict_types=1);

namespace Cms\Backup\Database;

use Cms\Database\Connection;

/**
 * Recreates tables from a backup, one record at a time. Foreign-key checks
 * are off while it runs. MySQL commits each DROP and CREATE on its own, so
 * a restore is not atomic: the pre-restore backup is the safety net
 * (ADR-030).
 *
 * @internal
 */
final class DatabaseLoader
{
    private const int BATCH_ROWS = 200;

    private ?string $table = null;
    /** @var list<string> */
    private array $columns = [];
    /** @var list<int> */
    private array $binary = [];
    /** @var list<string> */
    private array $restored = [];
    private int $rows = 0;

    public function __construct(private readonly Connection $db) {}

    public function begin(): void
    {
        $this->db->statement('SET FOREIGN_KEY_CHECKS = 0');
    }

    public function finish(): void
    {
        $this->db->statement('SET FOREIGN_KEY_CHECKS = 1');
    }

    /**
     * @param array<mixed> $schema the SCHEMA record
     */
    public function createTable(array $schema): void
    {
        $table = is_string($schema['table'] ?? null) ? $schema['table'] : '';
        $create = is_string($schema['create'] ?? null) ? $schema['create'] : '';
        if (preg_match('/^[A-Za-z0-9_]{1,56}$/D', $table) !== 1 || in_array($table, DatabaseDumper::EXCLUDED, true)
            || !str_starts_with($create, 'CREATE TABLE `' . DatabaseDumper::PLACEHOLDER . $table . '`')) {
            throw new \UnexpectedValueException('The backup contains an invalid table definition.');
        }
        $columns = [];
        foreach (is_array($schema['columns'] ?? null) ? $schema['columns'] : [] as $column) {
            if (!is_string($column) || preg_match('/^[A-Za-z0-9_]{1,64}$/D', $column) !== 1) {
                throw new \UnexpectedValueException('The backup contains an invalid column name.');
            }
            $columns[] = $column;
        }
        $binary = [];
        foreach (is_array($schema['binary'] ?? null) ? $schema['binary'] : [] as $index) {
            if (is_int($index) && isset($columns[$index])) {
                $binary[] = $index;
            }
        }
        $sql = str_replace('`' . DatabaseDumper::PLACEHOLDER, '`' . $this->db->prefix(), $create);
        if (str_contains($sql, '`' . DatabaseDumper::PLACEHOLDER)) {
            throw new \UnexpectedValueException('The backup contains an invalid table definition.');
        }
        $this->db->statement('DROP TABLE IF EXISTS ' . $this->db->quoteTable($table));
        $this->db->statement($sql);
        $this->table = $table;
        $this->columns = $columns;
        $this->binary = $binary;
        $this->restored[] = $table;
    }

    /** Drops a table of this site that the restored backup does not have (call between begin() and finish()). */
    public function dropTable(string $table): void
    {
        if (preg_match('/^[A-Za-z0-9_]{1,56}$/D', $table) !== 1 || in_array($table, DatabaseDumper::EXCLUDED, true)) {
            throw new \UnexpectedValueException('Invalid table name.');
        }
        $this->db->statement('DROP TABLE IF EXISTS ' . $this->db->quoteTable($table));
    }

    /** Loads a ROWS record (JSON lines) into the table created last. */
    public function insertRows(string $chunk): void
    {
        if ($this->table === null || $this->columns === []) {
            throw new \UnexpectedValueException('The backup has rows before their table.');
        }
        $batch = [];
        foreach (explode("\n", rtrim($chunk, "\n")) as $line) {
            $row = json_decode($line, true);
            if (!is_array($row) || count($row) !== count($this->columns)) {
                throw new \UnexpectedValueException('The backup contains an invalid row.');
            }
            $row = array_values($row);
            foreach ($this->binary as $index) {
                if (is_string($row[$index])) {
                    $decoded = base64_decode($row[$index], true);
                    if ($decoded === false) {
                        throw new \UnexpectedValueException('The backup contains an invalid binary value.');
                    }
                    $row[$index] = $decoded;
                }
            }
            $batch[] = $row;
            if (count($batch) === self::BATCH_ROWS) {
                $this->insert($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            $this->insert($batch);
        }
    }

    /**
     * @return list<string> tables recreated so far
     */
    public function restoredTables(): array
    {
        return $this->restored;
    }

    public function rowCount(): int
    {
        return $this->rows;
    }

    /**
     * @param list<list<mixed>> $rows
     */
    private function insert(array $rows): void
    {
        $columns = implode(', ', array_map(static fn(string $column): string => '`' . $column . '`', $this->columns));
        $placeholders = '(' . implode(', ', array_fill(0, count($this->columns), '?')) . ')';
        $bindings = [];
        foreach ($rows as $row) {
            foreach ($row as $value) {
                $bindings[] = is_bool($value) ? (int) $value : $value;
            }
        }
        $statement = $this->db->pdo()->prepare('INSERT INTO ' . $this->db->quoteTable((string) $this->table) . ' (' . $columns . ') VALUES ' . implode(', ', array_fill(0, count($rows), $placeholders)));
        foreach ($bindings as $i => $value) {
            $statement->bindValue($i + 1, $value, match (true) {
                $value === null => \PDO::PARAM_NULL,
                is_int($value) => \PDO::PARAM_INT,
                default => \PDO::PARAM_STR,
            });
        }
        $statement->execute();
        $this->rows += count($rows);
    }
}
