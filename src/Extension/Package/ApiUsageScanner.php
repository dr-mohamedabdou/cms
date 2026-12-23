<?php

declare(strict_types=1);

namespace Cms\Extension\Package;

/**
 * Finds references to core classes outside the public API in a plugin's PHP
 * files (PLUGIN_DEVELOPMENT.md §1): only Cms\Contracts\* and
 * Cms\Extension\Api\* may be used, and the test kit Cms\Testing\* in tests/. This is a review aid and a contract test,
 * not a sandbox (SECURITY.md §8.1).
 *
 * @internal
 */
final class ApiUsageScanner
{
    private const array ALLOWED = ['Cms\\Contracts\\', 'Cms\\Extension\\Api\\'];
    /** The test kit (ADR-037), allowed only in a plugin's tests/ directory, which the loader never loads. */
    private const string TESTING = 'Cms\\Testing\\';

    private function __construct() {}

    /**
     * @return list<array{file: string, line: int, name: string}>
     */
    public static function scan(string $directory, string $subdirectory = ''): array
    {
        $root = rtrim($directory, '/') . ($subdirectory === '' ? '' : '/' . trim($subdirectory, '/'));
        if (!is_dir($root)) {
            return [];
        }
        $problems = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo || !$file->isFile() || strtolower($file->getExtension()) !== 'php') {
                continue;
            }
            foreach (self::names((string) file_get_contents($file->getPathname())) as [$name, $line]) {
                $name = ltrim($name, '\\');
                if (!str_starts_with($name, 'Cms\\')) {
                    continue;
                }
                $relative = substr($file->getPathname(), strlen(rtrim($directory, '/')) + 1);
                $allowed = str_starts_with($relative, 'tests/') && str_starts_with($name, self::TESTING);
                foreach (self::ALLOWED as $prefix) {
                    $allowed = $allowed || str_starts_with($name, $prefix);
                }
                if (!$allowed) {
                    $problems[] = ['file' => $relative, 'line' => $line, 'name' => $name];
                }
            }
        }

        return $problems;
    }

    /**
     * @return list<array{0: string, 1: int}>
     */
    private static function names(string $code): array
    {
        $names = [];
        foreach (\PhpToken::tokenize($code) as $token) {
            if ($token->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                $names[] = [$token->text, $token->line];
            } elseif ($token->is(T_CONSTANT_ENCAPSED_STRING) && preg_match('/^[\'"]\\\\?Cms\\\\\\\\?[A-Za-z]/', $token->text) === 1) {
                // Class names written as strings ("Cms\\Database\\Connection").
                $names[] = [str_replace('\\\\', '\\', trim($token->text, '\'"')), $token->line];
            }
        }

        return $names;
    }
}
