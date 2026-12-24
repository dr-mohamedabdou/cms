<?php

declare(strict_types=1);

/*
 * Prepares a throwaway site for the end-to-end tests: empties the test
 * database tables with the e2e prefix, installs the CMS into a temporary site
 * root (CMS_SITE_ROOT) and creates the users the specs sign in as.
 * Prints the site root. Development and CI only.
 */
$env = static fn(string $name, string $default): string => is_string(getenv($name)) && getenv($name) !== '' ? (string) getenv($name) : $default;
$host = $env('E2E_DB_HOST', '127.0.0.1');
$port = (int) $env('E2E_DB_PORT', '3306');
$database = $env('E2E_DB_DATABASE', 'cms_e2e');
$user = $env('E2E_DB_USERNAME', 'cms');
$password = $env('E2E_DB_PASSWORD', 'cms');
$baseUrl = $env('E2E_BASE_URL', 'http://127.0.0.1:8099');
$prefix = 'e2e_';
$root = dirname(__DIR__, 3);
$site = $env('E2E_SITE_ROOT', sys_get_temp_dir() . '/cms-e2e-site');

$pdo = new PDO("mysql:host={$host};port={$port};dbname={$database};charset=utf8mb4", $user, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$pdo->exec('SET FOREIGN_KEY_CHECKS = 0');
$statement = $pdo->prepare('SHOW TABLES LIKE ?');
$statement->execute([$prefix . '%']);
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
$remove($site);
mkdir($site, 0o700, true);
file_put_contents($site . '/install.json', json_encode([
    'database' => ['host' => $host, 'port' => $port, 'name' => $database, 'user' => $user, 'password_env' => 'E2E_DB_PASSWORD', 'prefix' => $prefix],
    'site' => ['name' => 'Test Portal', 'base_url' => $baseUrl, 'default_language' => 'en', 'languages' => ['en', 'ar'], 'timezone' => 'Asia/Riyadh', 'environment' => 'development'],
    'admin' => ['email' => 'root@example.test', 'name' => 'Root Admin', 'password_env' => 'E2E_ADMIN_PASSWORD'],
], JSON_THROW_ON_ERROR));

$run = static function (string $command) use ($root, $site, $password): void {
    $environment = getenv() + ['CMS_SITE_ROOT' => $site, 'E2E_DB_PASSWORD' => $password, 'E2E_ADMIN_PASSWORD' => 'quiet lantern orchard 42'];
    $environment['CMS_SITE_ROOT'] = $site;
    $process = proc_open($command, [1 => STDERR, 2 => STDERR], $pipes, $root, $environment);
    if (!is_resource($process) || proc_close($process) !== 0) {
        fwrite(STDERR, "Failed: {$command}\n");
        exit(1);
    }
};
// The bundled default theme ships with the code; this site root is separate.
$copy = static function (string $from, string $to) use (&$copy): void {
    mkdir($to, 0o755, true);
    foreach (scandir($from) ?: [] as $entry) {
        if ($entry !== '.' && $entry !== '..') {
            is_dir($from . '/' . $entry) ? $copy($from . '/' . $entry, $to . '/' . $entry) : copy($from . '/' . $entry, $to . '/' . $entry);
        }
    }
};
$copy($root . '/extensions/themes/default', $site . '/extensions/themes/default');
// The forms module (ADR-033), a first-party plugin shipped in the package.
$copy($root . '/extensions/plugins/forms', $site . '/extensions/plugins/forms');
// The approval workflows module (ADR-035).
$copy($root . '/extensions/plugins/workflows', $site . '/extensions/plugins/workflows');
// The events and jobs modules (ADR-038).
$copy($root . '/extensions/plugins/events', $site . '/extensions/plugins/events');
$copy($root . '/extensions/plugins/jobs', $site . '/extensions/plugins/jobs');
// The staff directory module (ADR-039).
$copy($root . '/extensions/plugins/directory', $site . '/extensions/plugins/directory');
// The document management module (ADR-040).
$copy($root . '/extensions/plugins/documents', $site . '/extensions/plugins/documents');
// The advanced SEO module (ADR-041).
$copy($root . '/extensions/plugins/advanced-seo', $site . '/extensions/plugins/advanced-seo');
// The government module (ADR-042).
$copy($root . '/extensions/plugins/government', $site . '/extensions/plugins/government');
// The university module (ADR-043).
$copy($root . '/extensions/plugins/university', $site . '/extensions/plugins/university');
$php = escapeshellarg(PHP_BINARY);
$run("{$php} bin/cms install --config=" . escapeshellarg($site . '/install.json') . ' --no-interaction');
// A registry (ADR-044) built with the operator tools and throwaway keys made here, outside the web
// root, for the marketplace tests in specs/admin.spec.js: sample-notes 1.0.0 and 1.1.0, signed, reviewed and listed.
$registry = $site . '/registry';
$keys = $site . '/registry-keys';
mkdir($keys, 0o700, true);
$tool = static fn(string $script, string $arguments): string => "{$php} " . escapeshellarg($root . '/tools/marketplace/' . $script) . ' ' . $arguments;
$run($tool('keygen.php', '--out=' . escapeshellarg($keys . '/vendor.key') . ' --key-id=e2e-vendor'));
$run($tool('keygen.php', '--out=' . escapeshellarg($keys . '/registry.key') . ' --key-id=e2e-registry'));
$run($tool('registry.php', 'init --dir=' . escapeshellarg($registry) . ' --name=e2e'));
$publicKey = static function (string $file): string {
    $key = json_decode((string) file_get_contents($file), true, 4, JSON_THROW_ON_ERROR);
    if (!is_array($key) || !is_string($key['public_key'] ?? null)) {
        fwrite(STDERR, "Not a key file: {$file}\n");
        exit(1);
    }

    return $key['public_key'];
};
$run($tool('registry.php', 'vendor --dir=' . escapeshellarg($registry) . " --key-id=e2e-vendor --vendor='CMS examples' --public-key=" . escapeshellarg($publicKey($keys . '/vendor.key'))));
foreach (['1.0.0', '1.1.0'] as $version) {
    $source = "{$site}/registry-src/{$version}/sample-notes";
    $copy($root . '/examples/plugins/sample-notes', $source);
    $manifest = (string) file_get_contents($source . '/plugin.json');
    file_put_contents($source . '/plugin.json', (string) preg_replace('/"version":\s*"[^"]*"/', '"version": "' . $version . '"', $manifest, 1));
    $zip = "{$site}/registry-src/sample-notes-{$version}.zip";
    $run($tool('sign-package.php', '--key-file=' . escapeshellarg($keys . '/vendor.key') . ' --type=plugin --source=' . escapeshellarg($source) . ' --out=' . escapeshellarg($zip)));
    $run($tool('review.php', '--package=' . escapeshellarg($zip) . ' --out=' . escapeshellarg($site . '/registry-src')) . ' > /dev/null');
    $run($tool('registry.php', 'add --dir=' . escapeshellarg($registry) . ' --package=' . escapeshellarg($zip) . ' --review=' . escapeshellarg("{$site}/registry-src/sample-notes-{$version}.review.json")));
}
$run($tool('registry.php', 'build --dir=' . escapeshellarg($registry) . ' --key-file=' . escapeshellarg($keys . '/registry.key')));
// The development upload policy, so the upload form is part of the accessibility sweep; the registry is trusted by its key.
file_put_contents($site . '/config/security.php', '<?php' . "\n\nreturn " . var_export(['extensions' => [
    'install_mode' => 'any',
    'registries' => ['e2e' => ['index' => $registry . '/index.json', 'public_key' => $publicKey($keys . '/registry.key')]],
]], true) . ";\n");
$run("{$php} bin/cms extensions:refresh --no-interaction");
$run("{$php} bin/cms user:create editor@example.test --name='Nadia Editor' --role=editor --locale=ar --password-env=E2E_ADMIN_PASSWORD --no-interaction");
// An administrator without the super administrator's two-step requirement, for specs/forms.spec.js.
$run("{$php} bin/cms user:create admin@example.test --name='Omar Admin' --role=administrator --locale=en --password-env=E2E_ADMIN_PASSWORD --no-interaction");
$run("{$php} bin/cms plugin:install forms --no-interaction");
$run("{$php} bin/cms plugin:activate forms --no-interaction");
// A contributor and a second editor for specs/workflows.spec.js.
$run("{$php} bin/cms user:create writer@example.test --name='Rami Writer' --role=contributor --locale=en --password-env=E2E_ADMIN_PASSWORD --no-interaction");
$run("{$php} bin/cms user:create reviewer@example.test --name='Lina Reviewer' --role=editor --locale=en --password-env=E2E_ADMIN_PASSWORD --no-interaction");
$run("{$php} bin/cms plugin:install workflows --no-interaction");
$run("{$php} bin/cms plugin:activate workflows --no-interaction");
// The events, jobs, directory, documents, advanced SEO, government and university modules, for
// specs/events-jobs.spec.js, specs/directory.spec.js, specs/documents.spec.js, specs/advanced-seo.spec.js,
// specs/government.spec.js and specs/university.spec.js.
foreach (['events', 'jobs', 'directory', 'documents', 'advanced-seo', 'government', 'university'] as $module) {
    $run("{$php} bin/cms plugin:install {$module} --no-interaction");
    $run("{$php} bin/cms plugin:activate {$module} --no-interaction");
}

$run("{$php} " . escapeshellarg(__DIR__ . '/seed.php'));

echo $site, PHP_EOL;
