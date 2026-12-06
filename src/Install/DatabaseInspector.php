<?php

declare(strict_types=1);

namespace Cms\Install;

use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\DatabaseException;
use Cms\Database\Identifier;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;

/**
 * Pre-flight checks for the installer's database (INSTALLATION.md §3, step 3):
 * connection, server version, CREATE/DROP privileges and an empty table prefix.
 */
final class DatabaseInspector
{
    public const string MIN_MYSQL = '8.0.0';
    public const string MIN_MARIADB = '10.6.0';

    /**
     * @throws ValidationException
     */
    public function inspect(Connection $connection): void
    {
        try {
            $connection->pdo();
        } catch (DatabaseException) {
            throw ValidationException::single('db_host', 'install.db.connect_failed');
        }

        $version = $connection->serverVersion();
        $numeric = preg_match('/^(\d+\.\d+\.\d+)/', $version, $m) === 1 ? $m[1] : '0.0.0';
        $minimum = $connection->isMariaDb() ? self::MIN_MARIADB : self::MIN_MYSQL;
        if (version_compare($numeric, $minimum, '<')) {
            throw ValidationException::single('db_host', 'install.db.version');
        }

        if ($this->prefixedTables($connection) !== []) {
            throw ValidationException::single('db_prefix', 'install.db.not_empty');
        }

        $schema = new Schema($connection);
        $probe = 'install_probe_' . bin2hex(random_bytes(3));
        try {
            $schema->create($probe, static function (Blueprint $t): void {
                $t->id();
            });
            $schema->drop($probe);
        } catch (\PDOException|DatabaseException) {
            throw ValidationException::single('db_user', 'install.db.privileges');
        }
    }

    /**
     * Tables that already use the prefix. With an empty prefix, any table counts.
     *
     * @return list<string>
     */
    public function prefixedTables(Connection $connection): array
    {
        $prefix = $connection->prefix();
        $rows = $connection->select(
            'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
            [str_replace(['\\', '_', '%'], ['\\\\', '\\_', '\\%'], $prefix) . '%'],
        );
        $tables = [];
        foreach ($rows as $row) {
            if (is_string($row['t'] ?? null)) {
                $tables[] = $row['t'];
            }
        }

        return $tables;
    }

    /**
     * Drops every table with the connection's prefix. Used only to undo a failed
     * installation, which started from an empty prefix (verified by inspect()).
     */
    public function dropPrefixedTables(Connection $connection): void
    {
        $tables = $this->prefixedTables($connection);
        if ($tables === []) {
            return;
        }
        $connection->statement('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $connection->statement('DROP TABLE IF EXISTS ' . Identifier::quote($table));
            }
        } finally {
            $connection->statement('SET FOREIGN_KEY_CHECKS = 1');
        }
    }
}
