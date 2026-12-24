<?php

/*
 * Exports every UI string for a native-language review (ADR-045,
 * docs/RELEASE_READINESS.md §3) as a CSV that opens in a spreadsheet:
 *
 *   php tools/i18n/review-export.php --language=ar --output=arabic-review.csv
 *
 * The file starts with a UTF-8 byte order mark so that spreadsheets show
 * Arabic correctly. It contains no secrets and no content, only the
 * translation catalogues of the core, the shipped themes and the modules.
 */

declare(strict_types=1);

use Cms\Tools\I18n\ReviewExport;

$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';

$options = getopt('', ['language:', 'output:']);
$language = $options['language'] ?? 'ar';
$output = $options['output'] ?? null;
if (!is_string($language) || !is_string($output) || $output === '') {
    fwrite(STDERR, "Usage: php tools/i18n/review-export.php --output=FILE.csv [--language=ar]\n");
    exit(2);
}

try {
    $rows = ReviewExport::rows($root, $language);
} catch (\InvalidArgumentException $e) {
    fwrite(STDERR, $e->getMessage() . "\n");
    exit(2);
}
$csv = "\u{FEFF}" . ReviewExport::line(ReviewExport::HEADER);
foreach ($rows as $row) {
    $csv .= ReviewExport::line($row);
}
if (file_put_contents($output, $csv) === false) {
    fwrite(STDERR, 'Cannot write ' . $output . "\n");
    exit(1);
}
fwrite(STDOUT, sprintf("Wrote %d strings to %s\n", count($rows), $output));
