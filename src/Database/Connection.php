<?php

declare(strict_types=1);

namespace Cms\Database;

use Cms\Database\Query\QueryBuilder;

/**
 * Thin PDO wrapper for MySQL 8 / MariaDB 10.6+.
 *
 *  - Connects lazily, so requests that never touch the database never connect.
 *  - Prepared statements only; emulated prepares are disabled.
 *  - Session is pinned to utf8mb4, UTC and strict SQL mode.
 *  - Nested transactions use savepoints.
 *  - Table names are always given unprefixed; the connection applies the prefix.
 */
final class Connection
{
    private const string SQL_MODE = 'STRICT_ALL_TABLES,NO_ZERO_IN_DATE,NO_ZERO_DATE,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION';

    private ?\PDO $pdo = null;

    private int $transactionLevel = 0;

    /** Statements run on this connection (for query-count tests and diagnostics). */
    private int $queries = 0;

    public function __construct(private readonly DatabaseConfig $config) {}

    public function queryCount(): int
    {
        return $this->queries;
    }

    public function config(): DatabaseConfig
    {
        return $this->config;
    }

    public function pdo(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if (!$this->config->isConfigured()) {
            throw new DatabaseNotConfiguredException();
        }

        try {
            $pdo = new \PDO($this->config->dsn(), $this->config->username, $this->config->password, [
                \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
                \PDO::ATTR_DEFAULT_FETCH_MODE => \PDO::FETCH_ASSOC,
                \PDO::ATTR_EMULATE_PREPARES => false,
                \PDO::ATTR_STRINGIFY_FETCHES => false,
            ]);
            $pdo->exec(sprintf(
                "SET NAMES utf8mb4 COLLATE %s, time_zone = '+00:00', sql_mode = '%s'",
                $this->config->collation,
                self::SQL_MODE,
            ));
        } catch (\PDOException $e) {
            // Never include the DSN or credentials in the message.
            throw new DatabaseException('Could not connect to the database: ' . self::sanitizeMessage($e->getMessage()), 0, $e);
        }

        return $this->pdo = $pdo;
    }

    public function disconnect(): void
    {
        $this->pdo = null;
        $this->transactionLevel = 0;
    }

    public function prefix(): string
    {
        return $this->config->prefix;
    }

    /** Prefixed, validated, unquoted table name. */
    public function tableName(string $table): string
    {
        return Identifier::assertValid($this->config->prefix . Identifier::assertValid($table));
    }

    /** Prefixed and quoted table name, for use in SQL. */
    public function quoteTable(string $table): string
    {
        return '`' . $this->tableName($table) . '`';
    }

    public function table(string $table): QueryBuilder
    {
        return new QueryBuilder($this, $table);
    }

    /**
     * @param list<mixed>|array<string, mixed> $bindings
     *
     * @return list<array<string, mixed>>
     */
    public function select(string $sql, array $bindings = []): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->run($sql, $bindings)->fetchAll(\PDO::FETCH_ASSOC);

        return $rows;
    }

    /**
     * @param list<mixed>|array<string, mixed> $bindings
     *
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = []): ?array
    {
        /** @var array<string, mixed>|false $row */
        $row = $this->run($sql, $bindings)->fetch(\PDO::FETCH_ASSOC);

        return $row === false ? null : $row;
    }

    /**
     * @param list<mixed>|array<string, mixed> $bindings
     */
    public function scalar(string $sql, array $bindings = []): mixed
    {
        $value = $this->run($sql, $bindings)->fetchColumn();

        return $value === false ? null : $value;
    }

    /**
     * Executes a statement and returns the number of affected rows.
     *
     * @param list<mixed>|array<string, mixed> $bindings
     */
    public function statement(string $sql, array $bindings = []): int
    {
        return $this->run($sql, $bindings)->rowCount();
    }

    public function lastInsertId(): string
    {
        $id = $this->pdo()->lastInsertId();

        return $id === false ? '' : $id;
    }

    public function quote(string $value): string
    {
        $quoted = $this->pdo()->quote($value);
        if ($quoted === false) {
            throw new DatabaseException('Unable to quote value.');
        }

        return $quoted;
    }

    /**
     * Runs $callback in a transaction (or a savepoint when nested) and returns its result.
     *
     * Note: MySQL DDL statements cause an implicit commit and cannot be rolled back.
     *
     * @template T
     *
     * @param callable(self): T $callback
     *
     * @return T
     */
    public function transaction(callable $callback): mixed
    {
        $this->beginTransaction();
        try {
            $result = $callback($this);
            $this->commit();

            return $result;
        } catch (\Throwable $e) {
            $this->rollBack();

            throw $e;
        }
    }

    public function beginTransaction(): void
    {
        if ($this->transactionLevel === 0) {
            $this->pdo()->beginTransaction();
        } else {
            $this->pdo()->exec('SAVEPOINT cms_sp' . $this->transactionLevel);
        }
        ++$this->transactionLevel;
    }

    public function commit(): void
    {
        if ($this->transactionLevel === 0) {
            throw new DatabaseException('No active transaction to commit.');
        }
        --$this->transactionLevel;
        if ($this->transactionLevel === 0) {
            $this->pdo()->commit();
        } else {
            $this->pdo()->exec('RELEASE SAVEPOINT cms_sp' . $this->transactionLevel);
        }
    }

    public function rollBack(): void
    {
        if ($this->transactionLevel === 0) {
            throw new DatabaseException('No active transaction to roll back.');
        }
        --$this->transactionLevel;
        if ($this->transactionLevel === 0) {
            if ($this->pdo()->inTransaction()) {
                $this->pdo()->rollBack();
            }
        } else {
            $this->pdo()->exec('ROLLBACK TO SAVEPOINT cms_sp' . $this->transactionLevel);
        }
    }

    public function transactionLevel(): int
    {
        return $this->transactionLevel;
    }

    public function serverVersion(): string
    {
        $version = $this->pdo()->getAttribute(\PDO::ATTR_SERVER_VERSION);

        return is_string($version) ? $version : '';
    }

    public function isMariaDb(): bool
    {
        return stripos($this->serverVersion(), 'mariadb') !== false;
    }

    /**
     * @param list<mixed>|array<string, mixed> $bindings
     */
    private function run(string $sql, array $bindings): \PDOStatement
    {
        $statement = $this->pdo()->prepare($sql);
        ++$this->queries;
        foreach ($bindings as $key => $value) {
            $parameter = is_int($key) ? $key + 1 : ':' . ltrim($key, ':');
            [$value, $type] = self::bindable($value);
            $statement->bindValue($parameter, $value, $type);
        }
        $statement->execute();

        return $statement;
    }

    /**
     * @return array{0: mixed, 1: int}
     */
    private static function bindable(mixed $value): array
    {
        return match (true) {
            $value === null => [null, \PDO::PARAM_NULL],
            is_int($value) => [$value, \PDO::PARAM_INT],
            is_bool($value) => [$value ? 1 : 0, \PDO::PARAM_INT],
            is_float($value) => [(string) $value, \PDO::PARAM_STR],
            $value instanceof \DateTimeInterface => [
                \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                \PDO::PARAM_STR,
            ],
            $value instanceof \BackedEnum => [$value->value, is_int($value->value) ? \PDO::PARAM_INT : \PDO::PARAM_STR],
            is_string($value) => [$value, \PDO::PARAM_STR],
            $value instanceof \Stringable => [(string) $value, \PDO::PARAM_STR],
            default => throw new \InvalidArgumentException('Unsupported binding type: ' . get_debug_type($value)),
        };
    }

    private static function sanitizeMessage(string $message): string
    {
        return (string) preg_replace("/'[^']*'@'[^']*'/", "'***'@'***'", $message);
    }
}
