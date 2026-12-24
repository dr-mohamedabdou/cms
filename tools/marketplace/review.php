<?php

/*
 * Reviews a package before it is published in a registry (ADR-044,
 * docs/MARKETPLACE.md §5). Writes {slug}-{version}.review.json and .md
 * beside --out and exits 1 while findings are not accepted.
 *
 *   php tools/marketplace/review.php --package=acme-gallery-1.2.0.zip [--previous=acme-gallery-1.1.0.zip] [--accept=accept.json] [--out=DIR]
 *
 * accept.json lists the findings a reviewer read and accepts:
 *   [{"rule": "network", "file": "src/Feed.php", "line": 42, "reason": "Fetches the vendor's public feed."}]
 * ("line" is optional). The scan is an aid for the reviewer, not a proof of safety.
 */

declare(strict_types=1);

use Cms\Tools\Marketplace\PackageReviewer;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$options = getopt('', ['package:', 'previous:', 'accept:', 'out:']);
$package = $options['package'] ?? null;
if (!is_string($package)) {
    fwrite(STDERR, "Usage: php tools/marketplace/review.php --package=ZIP [--previous=ZIP] [--accept=JSON] [--out=DIR]\n");
    exit(2);
}
$acceptances = [];
if (is_string($options['accept'] ?? null)) {
    $decoded = json_decode((string) file_get_contents($options['accept']), true);
    if (!is_array($decoded) || !array_is_list($decoded)) {
        fwrite(STDERR, "The acceptance file must be a JSON list.\n");
        exit(2);
    }
    foreach ($decoded as $entry) {
        if (!is_array($entry) || !is_string($entry['rule'] ?? null) || !is_string($entry['file'] ?? null) || !is_string($entry['reason'] ?? null)
            || (isset($entry['line']) && !is_int($entry['line']))) {
            fwrite(STDERR, "Each acceptance needs rule, file and reason (and optionally line).\n");
            exit(2);
        }
        $acceptances[] = ['rule' => $entry['rule'], 'file' => $entry['file'], 'reason' => $entry['reason']] + (isset($entry['line']) ? ['line' => $entry['line']] : []);
    }
}
$out = is_string($options['out'] ?? null) ? rtrim((string) $options['out'], '/') : dirname($package);

try {
    $report = PackageReviewer::review($package, is_string($options['previous'] ?? null) ? $options['previous'] : null, $acceptances, new DateTimeImmutable('now', new DateTimeZone('UTC')));
} catch (Throwable $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(1);
}
$base = $out . '/' . $report->package['slug'] . '-' . $report->package['version'] . '.review';
file_put_contents($base . '.json', $report->toJson());
file_put_contents($base . '.md', PackageReviewer::markdown($report));
echo sprintf("%s: %d unaccepted and %d accepted findings. Report: %s.json\n", $report->passed() ? 'Passed' : 'Not passed', $report->unaccepted(), $report->accepted(), $base);
exit($report->passed() ? 0 : 1);
