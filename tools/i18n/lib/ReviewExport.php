<?php

declare(strict_types=1);

namespace Cms\Tools\I18n;

/**
 * Collects every UI string of the core, the shipped themes and the
 * first-party modules for a native-language review (ADR-045,
 * docs/RELEASE_READINESS.md §3): one row per key, with the English text,
 * the text under review and empty columns for the reviewer. A key missing
 * from either language is listed too, marked in the notes column.
 */
final class ReviewExport
{
    public const array HEADER = ['source', 'key', 'en', 'review_language', 'text', 'ok (y/n)', 'suggested text', 'notes'];

    /**
     * @return list<list<string>> rows, without the header
     */
    public static function rows(string $root, string $language): array
    {
        if (preg_match('/^[a-z]{2,3}$/D', $language) !== 1 || $language === 'en') {
            throw new \InvalidArgumentException('The review language must be a language code other than en, such as ar.');
        }
        $rows = [];
        foreach (self::catalogues($root) as $source => $files) {
            $english = self::load($files('en'));
            $other = self::load($files($language));
            $keys = array_keys($english + $other);
            sort($keys, SORT_STRING);
            foreach ($keys as $key) {
                $gap = match (true) {
                    !isset($english[$key]) => 'MISSING in en',
                    !isset($other[$key]) => 'MISSING in ' . $language,
                    default => '',
                };
                $rows[] = [$source, $key, $english[$key] ?? '', $language, $other[$key] ?? '', '', '', $gap];
            }
        }

        return $rows;
    }

    /**
     * One CSV line; a cell that a spreadsheet would run as a formula is prefixed with '.
     *
     * @param list<string> $cells
     */
    public static function line(array $cells): string
    {
        $stream = fopen('php://memory', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Cannot open a memory stream.');
        }
        fputcsv($stream, array_map(self::cell(...), $cells), ',', '"', '');
        rewind($stream);
        $line = (string) stream_get_contents($stream);
        fclose($stream);

        return $line;
    }

    private static function cell(string $text): string
    {
        return $text !== '' && in_array($text[0], ['=', '+', '-', '@', "\t", "\r"], true) ? "'" . $text : $text;
    }

    /**
     * Source label => language => catalogue file.
     *
     * @return array<string, \Closure(string): string>
     */
    private static function catalogues(string $root): array
    {
        $list = ['core' => static fn(string $language): string => $root . '/resources/lang/' . $language . '/messages.php'];
        foreach (['themes', 'plugins'] as $kind) {
            foreach (glob($root . '/extensions/' . $kind . '/*/lang/en.json') ?: [] as $file) {
                $directory = dirname($file);
                $list[substr($kind, 0, -1) . ':' . basename(dirname($directory))] = static fn(string $language): string => $directory . '/' . $language . '.json';
            }
        }

        return $list;
    }

    /**
     * @return array<string, string>
     */
    private static function load(string $file): array
    {
        if (!is_file($file)) {
            return [];
        }
        $data = str_ends_with($file, '.php') ? require $file : json_decode((string) file_get_contents($file), true);
        $messages = [];
        foreach (is_array($data) ? $data : [] as $key => $value) {
            if (is_string($value)) {
                $messages[(string) $key] = $value;
            }
        }

        return $messages;
    }
}
