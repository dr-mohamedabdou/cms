<?php

declare(strict_types=1);

namespace Cms\Extension\Api;

/**
 * Files in the plugin's private directory. Paths are relative, use "/" and
 * may not contain "..", hidden segments or a leading "/".
 *
 * @api
 */
interface PluginFiles
{
    /** A file's contents, or null when it does not exist. */
    public function read(string $path): ?string;

    /** Writes a file, creating its directories. */
    public function write(string $path, string $contents): void;

    /** Deletes a file if it exists. */
    public function delete(string $path): void;

    /** Whether a file exists. */
    public function exists(string $path): bool;

    /**
     * The files in a directory, relative to the plugin's storage.
     *
     * @return list<string> relative paths of the files in a directory ("" for the root)
     */
    public function list(string $directory = ''): array;
}
