<?php

declare(strict_types=1);

namespace Cms\Tests\Unit\Database;

use Cms\Database\Connection;
use Cms\Database\DatabaseConfig;
use Cms\Database\Migrations\Migration;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Schema\Blueprint;
use Cms\Database\Schema\ColumnDefinition;
use Cms\Database\Schema\Schema;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(Schema::class)]
#[CoversClass(Blueprint::class)]
#[CoversClass(ColumnDefinition::class)]
#[CoversClass(MigrationSource::class)]
#[CoversClass(Migration::class)]
final class SchemaTest extends TestCase
{
    private function schema(): Schema
    {
        return new Schema(new Connection(new DatabaseConfig('127.0.0.1', 3306, 'x', 'u', 'p', 'cms_')));
    }

    public function testCreateTableFollowsSchemaConventions(): void
    {
        $schema = $this->schema();
        $blueprint = $schema->blueprint('content_items');
        $blueprint->id();
        $blueprint->uuid()->comment("Public id, don't expose `id`");
        $blueprint->foreignId('author_id')->nullable();
        $blueprint->string('slug');
        $blueprint->enum('status', ['draft', 'published'])->default('draft');
        $blueprint->boolean('is_featured')->default(false);
        $blueprint->json('settings')->nullable();
        $blueprint->timestamps();
        $blueprint->softDeletes();
        $blueprint->unique(['uuid']);
        $blueprint->index(['status', 'created_at']);
        $blueprint->foreign('author_id')->references('users')->onDelete('set null');

        $sql = $schema->compileCreate($blueprint);

        self::assertSame(<<<'SQL'
            CREATE TABLE `cms_content_items` (
              `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
              `uuid` BINARY(16) NOT NULL COMMENT 'Public id, don\'t expose `id`',
              `author_id` BIGINT UNSIGNED NULL,
              `slug` VARCHAR(191) NOT NULL,
              `status` ENUM('draft','published') NOT NULL DEFAULT 'draft',
              `is_featured` TINYINT(1) NOT NULL DEFAULT 0,
              `settings` JSON NULL,
              `created_at` DATETIME(6) NOT NULL,
              `updated_at` DATETIME(6) NOT NULL,
              `deleted_at` DATETIME(6) NULL,
              PRIMARY KEY (`id`),
              UNIQUE KEY `cms_content_items_uuid_uq` (`uuid`),
              KEY `cms_content_items_status_created_at_idx` (`status`, `created_at`),
              CONSTRAINT `cms_content_items_author_id_fk` FOREIGN KEY (`author_id`) REFERENCES `cms_users` (`id`) ON DELETE SET NULL ON UPDATE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_520_ci
            SQL, $sql);
    }

    public function testAlterTable(): void
    {
        $schema = $this->schema();
        $blueprint = $schema->blueprint('users');
        $blueprint->string('timezone', 64)->nullable()->after('email');
        $blueprint->dropColumn('legacy');
        $blueprint->index(['timezone']);

        self::assertSame(
            'ALTER TABLE `cms_users` DROP COLUMN `legacy`, ADD COLUMN `timezone` VARCHAR(64) NULL AFTER `email`, ADD KEY `cms_users_timezone_idx` (`timezone`)',
            $schema->compileAlter($blueprint),
        );
        self::assertNull($schema->compileAlter($schema->blueprint('users')));
    }

    public function testLongIndexNamesAreShortenedDeterministically(): void
    {
        $blueprint = new Blueprint('a_very_long_table_name_for_testing', 'cms_');
        $name = $blueprint->index(['first_long_column_name', 'second_long_column_name']);

        self::assertLessThanOrEqual(64, strlen($name));
        self::assertSame($name, (new Blueprint('a_very_long_table_name_for_testing', 'cms_'))->index(['first_long_column_name', 'second_long_column_name']));
    }

    public function testLiteralQuotingEscapesSpecialCharacters(): void
    {
        self::assertSame("'it\\'s \\\\ fine'", Schema::quoteLiteral("it's \\ fine"));
    }

    public function testBlueprintRejectsInvalidDefinitions(): void
    {
        $blueprint = new Blueprint('t');
        $blueprint->id();

        try {
            $blueprint->string('id');
            self::fail('Duplicate column accepted');
        } catch (\LogicException) {
        }
        try {
            $blueprint->primary(['id']);
            self::fail('Second primary key accepted');
        } catch (\LogicException) {
        }
        try {
            $blueprint->enum('e', ["a'b"]);
            self::fail('Unsafe enum value accepted');
        } catch (\InvalidArgumentException) {
        }

        $this->expectException(\InvalidArgumentException::class);
        $blueprint->dateTime('x')->defaultExpression('NOW(); DROP TABLE t');
    }

    public function testMigrationSourceValidatesNamesAndFiles(): void
    {
        $dir = sys_get_temp_dir() . '/cms-mig-' . bin2hex(random_bytes(4));
        mkdir($dir);
        file_put_contents($dir . '/2026_01_02_000000_second.php', '<?php');
        file_put_contents($dir . '/2026_01_01_000000_first.php', '<?php');

        $source = new MigrationSource('plugin:acme-events', $dir);
        self::assertSame(['2026_01_01_000000_first', '2026_01_02_000000_second'], array_keys($source->files()));

        file_put_contents($dir . '/bad name.php', '<?php');
        try {
            $source->files();
            self::fail('Badly named migration accepted');
        } catch (\UnexpectedValueException) {
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }

        $this->expectException(\InvalidArgumentException::class);
        new MigrationSource('plugin:../../etc', $dir);
    }

    public function testMigrationReversibilityIsDetected(): void
    {
        $irreversible = new class extends Migration {
            public function up(Schema $schema, Connection $db): void {}
        };
        $reversible = new class extends Migration {
            public function up(Schema $schema, Connection $db): void {}

            public function down(Schema $schema, Connection $db): void {}
        };

        self::assertFalse($irreversible->isReversible());
        self::assertTrue($reversible->isReversible());
    }
}
