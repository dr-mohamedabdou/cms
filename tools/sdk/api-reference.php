<?php

/*
 * Builds the API reference (ADR-037): static HTML over the public API
 * (Cms\Contracts, Cms\Extension\Api, Cms\Testing), with pages for the
 * capabilities, events, filters and theme hooks. Refuses while a public
 * symbol has no docblock summary.
 *
 *   php tools/sdk/api-reference.php --output=build/api-reference
 */

declare(strict_types=1);

use Cms\Sdk\Reference\ApiSnapshot;
use Cms\Sdk\Reference\PublicApi;
use Cms\Sdk\Reference\ReferenceSite;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$options = getopt('', ['output:']);
$output = $options['output'] ?? null;
if (!is_string($output) || $output === '') {
    fwrite(STDERR, "Usage: php tools/sdk/api-reference.php --output=DIR\n");
    exit(2);
}
$api = new PublicApi($root);
$undocumented = (new ApiSnapshot($api))->undocumented();
if ($undocumented !== []) {
    fwrite(STDERR, "These public symbols have no docblock summary:\n  " . implode("\n  ", $undocumented) . "\n");
    exit(1);
}
$files = (new ReferenceSite($api))->build($output);
echo 'Wrote ' . count($files) . ' files to ' . $output . ".\n";
