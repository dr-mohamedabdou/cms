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
    public function read(string $path): ?string;

    public function write(string $path, string $contents): void;

    public function delete(string $path): void;

    public function exists(string $path): bool;

    /**
     * @return list<string> relative paths of the files in a directory ("" for the root)
     */
    public function list(string $directory = ''): array;
}
