<?php

declare(strict_types=1);

namespace Cms\Tests\Integration;

use Cms\Database\DatabaseException;
use Cms\Database\Migrations\IrreversibleMigrationException;
use Cms\Database\Migrations\MigrationRepository;
use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Database\Schema\Schema;
use Cms\Foundation\Clock\FrozenClock;
use Cms\Tests\Support\DatabaseTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;

#[CoversClass(Migrator::class)]
#[CoversClass(MigrationRepository::class)]
final class MigratorTest extends DatabaseTestCase
{
    private Schema $schema;

    private string $fixtures;

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = new Schema($this->db);
        $this->fixtures = dirname(__DIR__) . '/Fixtures';
    }

    /**
     * @param array<string, string> $sources source name => directory
     */
    private function migrator(array $sources): Migrator
    {
        $migrator = new Migrator($this->db, $this->schema, new MigrationRepository($this->db, $this->schema, new FrozenClock('2026-12-06 10:00:00')), new NullLogger());
        foreach ($sources as $name => $dir) {
            $migrator->addSource(new MigrationSource($name, $dir));
        }

        return $migrator;
    }

    public function testMigrateStatusAndRollbackRoundTrip(): void
    {
        $migrator = $this->migrator(['core' => $this->fixtures . '/migrations']);

        self::assertCount(2, $migrator->pending());
        self::assertSame([
            'core/2026_01_01_000001_create_widgets_table',
            'core/2026_01_02_000001_create_widget_parts_table',
        ], $migrator->migrate());

        self::assertTrue($this->schema->hasTable('widgets'));
        self::assertTrue($this->schema->hasTable('widget_parts'));
        self::assertTrue($this->schema->hasColumn('widgets', 'color'));
        self::assertSame([], $migrator->pending());
        self::assertSame([], $migrator->migrate(), 'Migrating twice is a no-op');

        $status = $migrator->status();
        self::assertCount(2, $status);
        self::assertTrue($status[0]->applied);
        self::assertSame(1, $status[0]->batch);
        self::assertSame('2026-12-06 10:00:00.000000', $status[0]->appliedAt);
        self::assertFalse($status[0]->modified);

        self::assertSame([
            'core/2026_01_02_000001_create_widget_parts_table',
            'core/2026_01_01_000001_create_widgets_table',
        ], $migrator->rollback('core'));

        self::assertFalse($this->schema->hasTable('widgets'));
        self::assertFalse($this->schema->hasTable('widget_parts'));
        self::assertCount(2, $migrator->pending());

        // Up again after down: the schema is fully reproducible.
        $migrator->migrate();
        self::assertTrue($this->schema->hasTable('widget_parts'));
    }

    public function testSourcesAreTrackedIndependentlyAndBatchesIncrement(): void
    {
        $migrator = $this->migrator(['core' => $this->fixtures . '/migrations']);
        $migrator->migrate();

        $migrator = $this->migrator(['core' => $this->fixtures . '/migrations', 'plugin:acme-ledger' => $this->fixtures . '/migrations-irreversible']);
        self::assertSame([['source' => 'plugin:acme-ledger', 'name' => '2026_02_01_000001_irreversible']], $migrator->pending());
        $migrator->migrate('plugin:acme-ledger');

        $statuses = $migrator->status('plugin:acme-ledger');
        self::assertCount(1, $statuses);
        self::assertSame(2, $statuses[0]->batch);

        // Rolling back core does not touch the plugin's migrations.
        $migrator->rollback('core');
        self::assertTrue($this->schema->hasTable('ledger'));
        self::assertFalse($this->schema->hasTable('widgets'));
    }

    public function testIrreversibleMigrationsRefuseToRollBackWithoutSideEffects(): void
    {
        $migrator = $this->migrator(['plugin:acme-ledger' => $this->fixtures . '/migrations-irreversible']);
        $migrator->migrate();

        try {
            $migrator->rollback('plugin:acme-ledger');
            self::fail('Rollback should be refused');
        } catch (IrreversibleMigrationException) {
        }

        self::assertTrue($this->schema->hasTable('ledger'));
        self::assertTrue($migrator->status()[0]->applied);
    }

    public function testModifiedAndFailingMigrationsAreReported(): void
    {
        $dir = sys_get_temp_dir() . '/cms-mig-' . bin2hex(random_bytes(4));
        mkdir($dir);
        copy($this->fixtures . '/migrations/2026_01_01_000001_create_widgets_table.php', $dir . '/2026_01_01_000001_create_widgets_table.php');
        file_put_contents($dir . '/2026_01_03_000001_broken.php', <<<'PHP'
            <?php
            return new class () extends Cms\Database\Migrations\Migration {
                public function up(Cms\Database\Schema\Schema $schema, Cms\Database\Connection $db): void
                {
                    $db->statement('THIS IS NOT SQL');
                }
            };
            PHP);

        try {
            $migrator = $this->migrator(['core' => $dir]);
            try {
                $migrator->migrate();
                self::fail('A failing migration must raise an error');
            } catch (DatabaseException $e) {
                self::assertStringContainsString('2026_01_03_000001_broken', $e->getMessage());
            }

            // The successful migration before it stays recorded; the failed one stays pending.
            $status = $migrator->status();
            self::assertTrue($status[0]->applied);
            self::assertFalse($status[1]->applied);

            file_put_contents($dir . '/2026_01_01_000001_create_widgets_table.php', "\n// edited after being applied\n", FILE_APPEND);
            self::assertTrue($migrator->status()[0]->modified);
        } finally {
            array_map('unlink', glob($dir . '/*') ?: []);
            rmdir($dir);
        }
    }
}
