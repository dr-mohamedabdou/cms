<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Update;

use Cms\Backup\Backup;
use Cms\Backup\BackupService;
use Cms\Database\Connection;
use Cms\Maintenance\MaintenanceMode;
use Cms\Update\UpdateException;
use Cms\Update\UpdateHealthCheck;
use Cms\Update\UpdateRecord;

/**
 * Apply, finish and roll back (ADR-030). The update-with-rollback E2E
 * (tests/e2e/specs/update.spec.js) runs the same against a real copy of the code.
 */
final class UpdateTest extends UpdateTestCase
{
    private const string MIGRATION = <<<'PHP'
        <?php

        declare(strict_types=1);

        use Cms\Database\Connection;
        use Cms\Database\Migrations\Migration;
        use Cms\Database\Schema\Blueprint;
        use Cms\Database\Schema\Schema;

        return new class extends Migration {
            public function up(Schema $schema, Connection $db): void
            {
                $schema->create('update_test', static function (Blueprint $t): void {
                    $t->id();
                });
                %s
            }

            public function down(Schema $schema, Connection $db): void
            {
                $schema->drop('update_test');
            }
        };
        PHP;

    public function testAnUpdateIsAppliedThenFinishedInTheNextProcess(): void
    {
        $page = $this->page('Before the update');
        file_put_contents($this->code . '/src/.htaccess', "Require all denied\n");
        $outcome = $this->updater()->apply($this->package('0.1.1', sprintf(self::MIGRATION, '')));

        self::assertSame(UpdateRecord::STAGED, $outcome->status);
        self::assertSame('new 0.1.1', $this->marker(), 'The new directories are in place.');
        // Regression: packages carry no dotfiles, so a swapped folder used to lose its deny rules.
        self::assertSame("Require all denied\n", file_get_contents($this->code . '/src/.htaccess'), 'The folder keeps its .htaccess');
        self::assertFileDoesNotExist($this->code . '/database/.htaccess', 'None is invented where there was none');
        self::assertTrue($this->app->make(MaintenanceMode::class)->isActive(), 'The site waits in maintenance mode.');
        self::assertSame('unfinished', $this->app->make(UpdateHealthCheck::class)->check()->message);
        self::assertFileExists($this->code . '/.cms-update/previous/0.1.0-dev/src/marker.txt');
        $pre = $this->app->make(BackupService::class)->list()[0];
        self::assertSame(Backup::PRE_UPDATE, $pre->trigger);

        try {
            $this->updater()->apply($this->package('0.1.2'));
            self::fail('A second update must wait.');
        } catch (UpdateException $e) {
            self::assertSame('updates.error.in_progress', $e->key);
        }

        $this->bootUpdater();
        $this->actAs(null);
        $finished = $this->updater()->finish();

        self::assertSame(UpdateRecord::SUCCEEDED, $finished->status, implode("\n", $finished->log));
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());
        self::assertTrue($this->tableExists('update_test'), 'The package migration ran.');
        self::assertSame('Before the update', $this->content()->require($page->uuid)->title);
        self::assertNull($this->updater()->staged());
        self::assertNotNull($this->updater()->last());
        $record = $this->updater()->history()[0];
        self::assertSame(UpdateRecord::SUCCEEDED, $record->status);
        self::assertSame('0.1.1', $record->toVersion);
        self::assertSame($pre->uuid, $record->backupUuid);
        self::assertSame('test-release', $record->keyId);
        self::assertSame('ok', $this->app->make(UpdateHealthCheck::class)->check()->message);
        self::assertTrue($this->db()->table('audit_log')->where('action', 'update.succeeded')->exists());
    }

    public function testAFailingFinishRollsTheCodeAndTheDatabaseBack(): void
    {
        $page = $this->page('Before the update');
        $this->updater()->apply($this->package('0.1.1', sprintf(self::MIGRATION, 'throw new \RuntimeException("Broken migration");')));
        self::assertSame('new 0.1.1', $this->marker());

        $this->bootUpdater();
        $this->actAs(null);
        $outcome = $this->updater()->finish();

        self::assertSame(UpdateRecord::ROLLED_BACK, $outcome->status, implode("\n", $outcome->log));
        self::assertStringContainsString('Broken migration', implode("\n", $outcome->log));
        self::assertSame('old', $this->marker(), 'The previous directories are back.');
        self::assertFalse($this->tableExists('update_test'), 'Tables created by the failed update are dropped.');
        self::assertSame('Before the update', $this->content()->require($page->uuid)->title);
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());
        self::assertNull($this->updater()->staged());
        self::assertSame(UpdateRecord::ROLLED_BACK, $this->updater()->history()[0]->status, 'The history survives the database rollback.');
        self::assertSame([], glob($this->code . '/src.cms-failed-*') ?: []);
        self::assertTrue($this->db()->table('audit_log')->where('action', 'update.rolled_back')->exists());

        // The same version can be tried again once fixed.
        $this->updater()->apply($this->package('0.1.1', sprintf(self::MIGRATION, '')));
        $this->bootUpdater();
        $this->actAs(null);
        self::assertSame(UpdateRecord::SUCCEEDED, $this->updater()->finish()->status);
    }

    public function testTheLastUpdateCanBeRolledBackByHand(): void
    {
        $this->updater()->apply($this->package('0.1.1', sprintf(self::MIGRATION, '')));
        $this->bootUpdater();
        $this->actAs(null);
        $this->updater()->finish();
        $page = $this->page('Written after the update');

        $outcome = $this->updater()->rollbackLast();

        self::assertSame(UpdateRecord::ROLLED_BACK, $outcome->status, implode("\n", $outcome->log));
        self::assertSame('old', $this->marker());
        self::assertFalse($this->tableExists('update_test'));
        self::assertFalse($this->db()->table('content_items')->where('title', 'Written after the update')->exists(), 'The database is as it was before the update.');
        self::assertNull($this->updater()->last());
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());
        unset($page);

        try {
            $this->updater()->rollbackLast();
            self::fail('There is nothing left to roll back.');
        } catch (UpdateException $e) {
            self::assertSame('updates.error.nothing_to_roll_back', $e->key);
        }
    }

    public function testARefusedPackageChangesNothing(): void
    {
        $other = \Cms\Tests\Support\UpdatePackageBuilder::keyPair();
        try {
            $this->updater()->apply($this->package('0.1.1', null, [], $other['secret']));
            self::fail('A package signed by an unknown key must be refused.');
        } catch (UpdateException $e) {
            self::assertSame('updates.error.signature', $e->key);
        }
        self::assertSame('old', $this->marker());
        self::assertFalse($this->app->make(MaintenanceMode::class)->isActive());
        self::assertSame([], $this->updater()->history());
        self::assertSame(0, $this->db()->table('backups')->count(), 'No backup is taken for a refused package.');
        self::assertSame(['.htaccess', 'lock'], array_values(array_diff(scandir($this->code . '/.cms-update') ?: [], ['.', '..'])), 'The extracted package is removed.');
    }

    public function testPlacedPackages(): void
    {
        $folder = $this->app->make(\Cms\Foundation\Paths::class)->storage('updates');
        mkdir($folder, 0o777, true);
        copy($this->package(), $folder . '/cms-0.1.1.zip');
        file_put_contents($folder . '/notes.txt', 'x');

        self::assertSame(['cms-0.1.1.zip'], $this->updater()->placed());
        self::assertSame('0.1.1', $this->updater()->inspect($this->updater()->placedPath('cms-0.1.1.zip'))->version);
        $this->expectException(UpdateException::class);
        $this->updater()->placedPath('../config/app.php');
    }

    private function tableExists(string $table): bool
    {
        return $this->db()->scalar('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = ?', [$this->db()->tableName($table)]) == 1;
    }

    private function db(): Connection
    {
        return $this->app->make(Connection::class);
    }
}
