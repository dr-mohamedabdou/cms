<?php

/*
 * Writes the public API snapshot (ADR-037): every public symbol of
 * Cms\Contracts, Cms\Extension\Api and Cms\Testing with its signature.
 * Run it after changing the public API and commit the result with a
 * CHANGELOG entry; PublicApiTest fails until the two match.
 *
 *   php tools/sdk/api-snapshot.php           write tests/Fixtures/sdk/public-api.txt
 *   php tools/sdk/api-snapshot.php --check   exit 1 when the file is out of date
 */

declare(strict_types=1);

use Cms\Sdk\Reference\ApiSnapshot;
use Cms\Sdk\Reference\PublicApi;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$file = $root . '/tests/Fixtures/sdk/public-api.txt';
$snapshot = (new ApiSnapshot(new PublicApi($root)))->render();
if (in_array('--check', $argv, true)) {
    if (!is_file($file) || file_get_contents($file) !== $snapshot) {
        fwrite(STDERR, "The public API differs from tests/Fixtures/sdk/public-api.txt. Run php tools/sdk/api-snapshot.php and record the change in CHANGELOG.md.\n");
        exit(1);
    }
    echo "The public API snapshot is current.\n";
    exit(0);
}
if (!is_dir(dirname($file))) {
    mkdir(dirname($file), 0o775, true);
}
file_put_contents($file, $snapshot);
echo 'Wrote ' . substr_count($snapshot, "\n") . " lines to tests/Fixtures/sdk/public-api.txt.\n";
