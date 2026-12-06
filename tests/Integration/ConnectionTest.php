<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Database\DatabaseException;
use Cms\Database\Query\QueryBuilder;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\Schema;
use Cms\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;

#[CoversClass(Connection::class)]
#[CoversClass(QueryBuilder::class)]
#[CoversClass(Schema::class)]
final class ConnectionTest extends DatabaseTestCase
{
    private Schema $schema;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new Schema($this->db);
        $this->schema->create('notes', static function (Blueprint $t): void {
            $t->id();
            $t->uuid();
            $t->string('title', 255);
            $t->text('body')->nullable();
            $t->integer('views')->default(0);
            $t->boolean('pinned')->default(false);
            $t->json('meta')->nullable();
            $t->dateTime('created_at');
            $t->unique(['uuid']);
        });
    }

    public function testSessionIsUtcUtf8mb4AndStrict(): void
    {
        self::assertSame('+00:00', $this->db->scalar('SELECT @@session.time_zone'));
        self::assertSame('utf8mb4', $this->db->scalar('SELECT @@character_set_client'));
        $sqlMode = $this->db->scalar('SELECT @@session.sql_mode');
        self::assertIsString($sqlMode);
        self::assertStringContainsString('STRICT_ALL_TABLES', $sqlMode);
        self::assertMatchesRegularExpression('/^(8\.|1[01]\.|\d+\.\d+\.\d+-MariaDB)/', $this->db->serverVersion());
    }

    public function testCrudRoundTripPreservesArabicAndEmoji(): void
    {
        $uuid = random_bytes(16);
        $created = new \DateTimeImmutable('2026-12-06 12:30:15.123456', new \DateTimeZone('Asia/Riyadh'));
        $id = $this->db->table('notes')->insertGetId([
            'uuid' => $uuid,
            'title' => 'بوابة الحكومة الإلكترونية 🇸🇦',
            'body' => null,
            'views' => 5,
            'pinned' => true,
            'meta' => json_encode(['lang' => 'ar'], JSON_THROW_ON_ERROR),
            'created_at' => $created,
        ]);

        $row = $this->db->table('notes')->where('id', $id)->first();
        self::assertNotNull($row);
        self::assertSame('بوابة الحكومة الإلكترونية 🇸🇦', $row['title']);
        self::assertSame($uuid, $row['uuid']);
        self::assertNull($row['body']);
        self::assertEquals(1, $row['pinned']);
        self::assertSame('2026-12-06 09:30:15.123456', $row['created_at'], 'Datetimes are stored in UTC');

        self::assertSame(1, $this->db->table('notes')->where('id', $id)->update(['views' => 6]));
        self::assertEquals(6, $this->db->table('notes')->where('id', $id)->value('views'));
        self::assertSame(1, $this->db->table('notes')->count());
        self::assertTrue($this->db->table('notes')->where('title', 'LIKE', '%الحكومة%')->exists());
        self::assertSame(1, $this->db->table('notes')->where('id', $id)->delete());
        self::assertFalse($this->db->table('notes')->exists());
    }

    public function testBoundValuesCannotInjectSql(): void
    {
        $this->insertNote('a');
        $rows = $this->db->table('notes')->where('title', "a' OR '1'='1")->get();

        self::assertSame([], $rows);
        self::assertSame(1, $this->db->table('notes')->count());
    }

    public function testTransactionsCommitAndRollBackWithNestedSavepoints(): void
    {
        $this->db->transaction(function (Connection $db): void {
            $this->insertNote('outer');
            try {
                $db->transaction(function (): void {
                    $this->insertNote('inner');

                    throw new \RuntimeException('abort inner');
                });
            } catch (\RuntimeException) {
            }
        });

        self::assertSame(['outer'], array_column($this->db->table('notes')->select('title')->get(), 'title'));
        self::assertSame(0, $this->db->transactionLevel());

        try {
            $this->db->transaction(function (): void {
                $this->insertNote('discarded');

                throw new \RuntimeException('abort');
            });
        } catch (\RuntimeException) {
        }
        self::assertSame(1, $this->db->table('notes')->count());
    }

    public function testSchemaIntrospectionAndAlteration(): void
    {
        self::assertTrue($this->schema->hasTable('notes'));
        self::assertFalse($this->schema->hasTable('missing'));
        self::assertTrue($this->schema->hasColumn('notes', 'title'));

        $this->schema->table('notes', static function (Blueprint $t): void {
            $t->string('slug')->nullable()->after('title');
            $t->index(['slug']);
        });
        self::assertSame(['id', 'uuid', 'title', 'slug', 'body', 'views', 'pinned', 'meta', 'created_at'], $this->schema->columns('notes'));

        $collation = $this->db->scalar(
            'SELECT TABLE_COLLATION FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?',
            [$this->db->tableName('notes')],
        );
        self::assertSame('utf8mb4_unicode_520_ci', $collation);

        $this->schema->drop('notes');
        self::assertFalse($this->schema->hasTable('notes'));
    }

    public function testStrictModeRejectsInvalidData(): void
    {
        $this->expectException(\PDOException::class);
        $this->db->table('notes')->insert(['uuid' => random_bytes(16), 'title' => str_repeat('x', 300), 'created_at' => new \DateTimeImmutable()]);
    }

    public function testConnectionErrorsDoNotLeakCredentials(): void
    {
        $config = self::configFromEnvironment('x_');
        self::assertNotNull($config);
        $bad = new Connection(new DatabaseConfig($config->host, $config->port, $config->database, 'no_such_user', 'TopSecretPw!', 'x_'));

        try {
            $bad->pdo();
            self::fail('Connection should fail');
        } catch (DatabaseException $e) {
            self::assertStringNotContainsString('TopSecretPw!', $e->getMessage());
            self::assertStringNotContainsString('no_such_user', $e->getMessage());
        }
    }

    private function insertNote(string $title): void
    {
        $this->db->table('notes')->insert(['uuid' => random_bytes(16), 'title' => $title, 'created_at' => new \DateTimeImmutable()]);
    }
}
