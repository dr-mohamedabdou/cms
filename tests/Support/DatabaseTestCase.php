<?php

declare(strict_types=1);

namespace Cms\Tests\Support;

use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Database\Row;
use PHPUnit\Framework\TestCase;

/**
 * Integration tests against a real MySQL/MariaDB server.
 *
 * Configure with environment variables (CI sets them; skipped when absent):
 *   CMS_TEST_DB_HOST, CMS_TEST_DB_PORT, CMS_TEST_DB_DATABASE,
 *   CMS_TEST_DB_USERNAME, CMS_TEST_DB_PASSWORD
 *
 * Each test gets a random table prefix and all its tables are dropped afterwards,
 * so tests are isolated and parallel-safe.
 */
abstract class DatabaseTestCase extends TestCase
{
    protected Connection $db;

    protected function setUp(): void
    {
        parent::setUp();
        $config = self::configFromEnvironment('t' . bin2hex(random_bytes(4)) . '_');
        if ($config === null) {
            self::markTestSkipped('Set CMS_TEST_DB_* environment variables to run database integration tests.');
        }
        $this->db = new Connection($config);
    }

    protected function tearDown(): void
    {
        if (isset($this->db)) {
            $this->dropPrefixedTables($this->db);
            $this->db->disconnect();
        }
        parent::tearDown();
    }

    public static function configFromEnvironment(string $prefix): ?DatabaseConfig
    {
        $host = getenv('CMS_TEST_DB_HOST');
        if (!is_string($host) || $host === '') {
            return null;
        }

        return new DatabaseConfig(
            host: $host,
            port: (int) (getenv('CMS_TEST_DB_PORT') ?: 3306),
            database: (string) (getenv('CMS_TEST_DB_DATABASE') ?: 'cms_test'),
            username: (string) (getenv('CMS_TEST_DB_USERNAME') ?: 'root'),
            password: (string) (getenv('CMS_TEST_DB_PASSWORD') ?: ''),
            prefix: $prefix,
        );
    }

    protected function dropPrefixedTables(Connection $db): void
    {
        $tables = $db->select(
            'SELECT TABLE_NAME AS t FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME LIKE ?',
            [str_replace('_', '\\_', $db->prefix()) . '%'],
        );
        if ($tables === []) {
            return;
        }
        $db->statement('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($tables as $row) {
            $db->statement('DROP TABLE IF EXISTS `' . str_replace('`', '', Row::string($row, 't')) . '`');
        }
        $db->statement('SET FOREIGN_KEY_CHECKS = 1');
    }
}
