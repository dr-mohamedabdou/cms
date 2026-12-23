<?php

declare(strict_types=1);

namespace Cms\Tests\Integration\Update;

use Cms\Database\Migrations\MigrationSource;
use Cms\Database\Migrations\Migrator;
use Cms\Foundation\Paths;
use Cms\Testing\Support\TestApplication;
use Cms\Tests\Integration\Content\ContentTestCase;
use Cms\Tests\Support\UpdatePackageBuilder;
use Cms\Update\DirectorySwapper;
use Cms\Update\Updater;

/**
 * Updates against a throwaway code root (the repository is never swapped):
 * its `src` holds a marker file and its `database/migrations` is an extra
 * migration source, so a package can bring a migration.
 */
abstract class UpdateTestCase extends ContentTestCase
{
    protected string $code;
    /** @var array{secret: string, public: string} */
    protected array $key;

    protected function setUp(): void
    {
        $this->key = UpdatePackageBuilder::keyPair();
        parent::setUp();
        $this->code = sys_get_temp_dir() . '/cms-update-code-' . bin2hex(random_bytes(6));
        mkdir($this->code . '/src', 0o777, true);
        mkdir($this->code . '/database/migrations', 0o777, true);
        file_put_contents($this->code . '/src/marker.txt', 'old');
        $this->bootUpdater();
        $this->actAs(null);
    }

    protected function tearDown(): void
    {
        TestApplication::removeDirectory($this->code);
        parent::tearDown();
    }

    /** Rebuilds the services around the fake code root, as a new process would. */
    protected function bootUpdater(): void
    {
        $this->reboot(['security' => ['updates' => ['trusted_keys' => [UpdatePackageBuilder::KEY_ID => $this->key['public']]]], 'updates' => ['finish' => 'request']]);
        $real = $this->app->make(Paths::class);
        $paths = new Paths($this->code, dirname($real->storage()), $real->public());
        $container = $this->app->container();
        self::assertInstanceOf(\DI\Container::class, $container);
        $container->set(DirectorySwapper::class, new DirectorySwapper($paths));
        $this->app->make(Migrator::class)->addSource(new MigrationSource('plugin:updatetest', $this->code . '/database/migrations'));
    }

    protected function updater(): Updater
    {
        return $this->app->make(Updater::class);
    }

    /**
     * A package replacing src (marker "new") and database (with $migration as a migration, if given).
     *
     * @param array<string, mixed> $manifestChanges
     */
    protected function package(string $version = '0.1.1', ?string $migration = null, array $manifestChanges = [], ?string $secret = null): string
    {
        $files = ['src/marker.txt' => 'new ' . $version];
        $files['database/migrations/' . ($migration === null ? 'README' : '2099_01_01_000000_update_test.php')] = $migration ?? 'no migrations';
        $zip = $this->app->make(Paths::class)->storage('tmp/' . bin2hex(random_bytes(4)) . '.zip');
        @mkdir(dirname($zip), 0o777, true);

        return UpdatePackageBuilder::build($zip, $version, '0.1.0-dev', ['src', 'database'], $files, $secret ?? $this->key['secret'], manifestChanges: $manifestChanges);
    }

    protected function marker(): string
    {
        return (string) file_get_contents($this->code . '/src/marker.txt');
    }
}
