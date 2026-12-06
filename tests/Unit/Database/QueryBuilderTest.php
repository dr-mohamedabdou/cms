<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Database;

use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Database\DatabaseNotConfiguredException;
use Cms\Database\Query\QueryBuilder;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

/**
 * SQL compilation only; no database server needed.
 */
#[CoversClass(QueryBuilder::class)]
#[CoversClass(Connection::class)]
#[CoversClass(DatabaseConfig::class)]
final class QueryBuilderTest extends TestCase
{
    private function db(string $prefix = 'cms_'): Connection
    {
        return new Connection(new DatabaseConfig('127.0.0.1', 3306, 'x', 'u', 'p', $prefix));
    }

    public function testSelectWithWheresOrderAndLimit(): void
    {
        [$sql, $bindings] = $this->db()->table('content_items')
            ->select('id', 'title as heading')
            ->where('status', 'published')
            ->where('views', '>=', 10)
            ->whereIn('language_code', ['ar', 'en'])
            ->whereNull('deleted_at')
            ->orderBy('published_at', 'desc')
            ->limit(20)
            ->offset(40)
            ->toSelectSql();

        self::assertSame(
            'SELECT `id`, `title` AS `heading` FROM `cms_content_items` WHERE `status` = ? AND `views` >= ? AND `language_code` IN (?, ?) AND `deleted_at` IS NULL ORDER BY `published_at` DESC LIMIT 20 OFFSET 40',
            $sql,
        );
        self::assertSame(['published', 10, 'ar', 'en'], $bindings);
    }

    public function testGroupedConditions(): void
    {
        [$sql, $bindings] = $this->db()->table('users')
            ->where('status', 'active')
            ->where(static fn(QueryBuilder $q) => $q->where('email', 'a@x.test')->orWhere('username', 'a'))
            ->toSelectSql();

        self::assertSame('SELECT * FROM `cms_users` WHERE `status` = ? AND (`email` = ? OR `username` = ?)', $sql);
        self::assertSame(['active', 'a@x.test', 'a'], $bindings);
    }

    public function testEmptyInListMatchesNothing(): void
    {
        [$sql] = $this->db()->table('t')->whereIn('id', [])->toSelectSql();
        self::assertSame('SELECT * FROM `cms_t` WHERE 1 = 0', $sql);

        [$sql] = $this->db()->table('t')->whereNotIn('id', [])->toSelectSql();
        self::assertSame('SELECT * FROM `cms_t` WHERE 1 = 1', $sql);
    }

    public function testInsertUpdateDelete(): void
    {
        $db = $this->db('');

        self::assertSame(
            ['INSERT INTO `t` (`a`, `b`) VALUES (?, ?)', [1, 'x']],
            $db->table('t')->toInsertSql(['a' => 1, 'b' => 'x']),
        );
        self::assertSame(
            ['UPDATE `t` SET `a` = ? WHERE `id` = ?', [2, 5]],
            $db->table('t')->where('id', 5)->toUpdateSql(['a' => 2]),
        );
        self::assertSame(
            ['DELETE FROM `t` WHERE `id` = ?', [5]],
            $db->table('t')->where('id', 5)->toDeleteSql(),
        );
    }

    public function testUnconstrainedWritesAreRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->db()->table('users')->toDeleteSql();
    }

    public function testUnconstrainedUpdateIsRefused(): void
    {
        $this->expectException(\LogicException::class);
        $this->db()->table('users')->toUpdateSql(['status' => 'suspended']);
    }

    /**
     * @return iterable<string, array{\Closure(QueryBuilder): mixed}>
     */
    public static function injectionAttempts(): iterable
    {
        yield 'column' => [static fn(QueryBuilder $q) => $q->where('id; DROP TABLE users', 1)];
        yield 'operator' => [static fn(QueryBuilder $q) => $q->where('id', '= 1 OR 1 =', 1)];
        yield 'order direction' => [static fn(QueryBuilder $q) => $q->orderBy('id', 'desc; --')];
        yield 'select column' => [static fn(QueryBuilder $q) => $q->select('id, password_hash')];
        yield 'insert column' => [static fn(QueryBuilder $q) => $q->toInsertSql(['`a`' => 1])];
        yield 'null comparison' => [static fn(QueryBuilder $q) => $q->where('a', '=', null)];
    }

    /**
     * @param \Closure(QueryBuilder): mixed $attempt
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('injectionAttempts')]
    public function testUnsafeInputIsRejected(\Closure $attempt): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $attempt($this->db()->table('users'));
    }

    public function testInvalidTableNameAndPrefixAreRejected(): void
    {
        try {
            $this->db()->table('users`; DROP');
            self::fail('Expected exception');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        new DatabaseConfig('h', 3306, 'd', 'u', 'p', 'Bad-Prefix');
    }

    public function testUnconfiguredDatabaseFailsClearlyOnFirstUse(): void
    {
        $db = new Connection(new DatabaseConfig('127.0.0.1', 3306, '', '', ''));

        $this->expectException(DatabaseNotConfiguredException::class);
        $db->pdo();
    }

    public function testConfigDescriptionNeverContainsThePassword(): void
    {
        $config = new DatabaseConfig('db', 3306, 'site', 'user', 'S3cret!');

        self::assertStringNotContainsString('S3cret!', json_encode($config->describe(), JSON_THROW_ON_ERROR));
        self::assertSame('mysql:host=db;port=3306;dbname=site;charset=utf8mb4', $config->dsn());
    }
}
