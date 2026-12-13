<?php

declare(strict_types=1);

/*
 * For the update-with-rollback E2E: copies the code (vendor packages are
 * linked, the Composer autoloader is copied so classes load from the copy),
 * installs a site with the table prefix upd_, trusts a throwaway release key
 * and places two signed packages in storage/updates/:
 *
 *  - cms-0.1.1.zip: a newer src and a migration that creates a table;
 *  - cms-0.1.2.zip: a migration that fails, so the update is rolled back.
 *
 * Prints the code root of the copy. Development and CI only.
 */

use Cms\Foundation\Version;
use Cms\Tests\Support\UpdatePackageBuilder;

$repo = dirname(__DIR__, 3);
require $repo . '/vendor/autoload.php';

$env = static fn(string $name, string $default): string => is_string(getenv($name)) && getenv($name) !== '' ? (string) getenv($name) : $default;
$host = $env('E2E_DB_HOST', '127.0.0.1');
$port = (int) $env('E2E_DB_PORT', '3306');
$database = $env('E2E_DB_DATABASE', 'cms_e2e');
$user = $env('E2E_DB_USERNAME', 'cms');
$password = $env('E2E_DB_PASSWORD', 'cms');
$baseUrl = $env('E2E_UPDATE_BASE_URL', 'http://127.0.0.1:8098');
$prefix = 'upd_';
$base = $env('E2E_UPDATE_ROOT', sys_get_temp_dir() . '/cms-e2e-update');
$code = $base . '/code';
$site = $base . '/site';

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$statement = $pdo->prepare('SHOW TABLES LIKE ?');
$statement->execute(['upd\_%']);
foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $table) {
    if (is_string($table)) {
        $pdo->exec('DROP TABLE `' . str_replace('`', '', $table) . '`');
    }
}
$pdo->exec('SET FOREIGN_KEY_CHECKS = 1');

$remove = static function (string $path) use (&$remove): void {
    if (is_dir($path) && !is_link($path)) {
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry !== '.' && $entry !== '..') {
                $remove($path . '/' . $entry);
            }
        }
        rmdir($path);
    } elseif (file_exists($path) || is_link($path)) {
        unlink($path);
    }
};
$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0o755, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            is_dir($from . '/' . $entry) && !is_link($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }
};
$remove($base);
foreach (['bin', 'bootstrap', 'config/defaults', 'database', 'resources', 'src', 'public/assets/core'] as $directory) {
    $copy($repo . '/' . $directory, $code . '/' . $directory);
}
copy($repo . '/public/index.php', $code . '/public/index.php');
copy($repo . '/public/.htaccess', $code . '/public/.htaccess');
copy($repo . '/composer.json', $code . '/composer.json');
mkdir($code . '/vendor', 0o755, true);
foreach (scandir($repo . '/vendor') ?: [] as $entry) {
    if ($entry === '.' || $entry === '..') {
        continue;
    }
    if ($entry === 'composer') {
        $copy($repo . '/vendor/composer', $code . '/vendor/composer');
    } elseif ($entry === 'autoload.php') {
        copy($repo . '/vendor/autoload.php', $code . '/vendor/autoload.php');
    } else {
        symlink($repo . '/vendor/' . $entry, $code . '/vendor/' . $entry);
    }
}
file_put_contents($code . '/router.php', str_replace("dirname(__DIR__, 3) . '/public'", var_export($code . '/public', true), (string) file_get_contents(__DIR__ . '/router.php')));

mkdir($site . '/extensions/themes', 0o700, true);
$copy($repo . '/extensions/themes/default', $site . '/extensions/themes/default');
file_put_contents($site . '/install.json', json_encode([
    'database' => ['host' => $host, 'port' => $port, 'name' => $database, 'user' => $user, 'password_env' => 'E2E_DB_PASSWORD', 'prefix' => $prefix],
    'site' => ['name' => 'Update Portal', 'base_url' => $baseUrl, 'default_language' => 'en', 'languages' => ['en'], 'timezone' => 'UTC', 'environment' => 'development'],
    'admin' => ['email' => 'root@example.test', 'name' => 'Root Admin', 'password_env' => 'E2E_ADMIN_PASSWORD'],
], JSON_THROW_ON_ERROR));
$environment = getenv() + ['E2E_DB_PASSWORD' => $password, 'E2E_ADMIN_PASSWORD' => 'quiet lantern orchard 42'];
$environment['CMS_SITE_ROOT'] = $site;
$process = proc_open([PHP_BINARY, 'bin/cms', 'install', '--config=' . $site . '/install.json', '--no-interaction'], [1 => STDERR, 2 => STDERR], $pipes, $code, $environment);
if (!is_resource($process) || proc_close($process) !== 0) {
    fwrite(STDERR, "The update site could not be installed.\n");
    exit(1);
}

$key = UpdatePackageBuilder::keyPair();
file_put_contents($site . '/config/security.php', "<?php\n\nreturn ['updates' => ['trusted_keys' => [" . var_export(UpdatePackageBuilder::KEY_ID, true) . ' => ' . var_export($key['public'], true) . "]]];\n");

$migration = static fn(string $body): string => <<<PHP
    <?php

    declare(strict_types=1);

    use Cms\\Database\\Connection;
    use Cms\\Database\\Migrations\\Migration;
    use Cms\\Database\\Schema\\Blueprint;
    use Cms\\Database\\Schema\\Schema;

    return new class extends Migration {
        public function up(Schema \$schema, Connection \$db): void
        {
            {$body}
        }

        public function down(Schema \$schema, Connection \$db): void
        {
        }
    };
    PHP;
$package = static function (string $version, array $migrations) use ($repo, $site, $key): void {
    $files = UpdatePackageBuilder::tree($repo, 'src') + UpdatePackageBuilder::tree($repo, 'database');
    $files['src/Foundation/Version.php'] = str_replace("CORE = '" . Version::CORE . "'", "CORE = '{$version}'", $files['src/Foundation/Version.php']);
    foreach ($migrations as $name => $contents) {
        if (is_string($contents)) {
            $files['database/migrations/' . $name] = $contents;
        }
    }
    @mkdir($site . '/storage/updates', 0o750, true);
    UpdatePackageBuilder::build($site . '/storage/updates/cms-' . $version . '.zip', $version, Version::CORE, ['src', 'database'], $files, $key['secret']);
};
$package('0.1.1', ['2099_01_01_000000_create_update_marker.php' => $migration("\$schema->create('update_marker', static function (Blueprint \$t): void { \$t->id(); });")]);
$package('0.1.2', [
    '2099_01_01_000000_create_update_marker.php' => $migration("\$schema->create('update_marker', static function (Blueprint \$t): void { \$t->id(); });"),
    '2099_02_01_000000_broken.php' => $migration("\$schema->create('update_broken', static function (Blueprint \$t): void { \$t->id(); }); throw new \\RuntimeException('This migration fails on purpose.');"),
]);

echo $code, PHP_EOL;
