<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Foundation\Paths;

/**
 * storage/extensions/plugins.json: the active plugins, read on every
 * request before the database is available (ADR-029). The extensions table
 * is the record; this file is rebuilt from it after every lifecycle change
 * (and by `bin/cms extension:sync`).
 *
 * Shape: {"plugins": {slug: {"version", "entry", "autoload": {namespace: dir}, "capabilities": [...]}}}
 *
 * @internal
 */
final readonly class StateFile
{
    public function __construct(private Paths $paths) {}

    public static function path(Paths $paths): string
    {
        return $paths->storage('extensions/plugins.json');
    }

    /**
     * @return array<string, PluginState>
     */
    public static function read(Paths $paths): array
    {
        $file = self::path($paths);
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        $plugins = is_array($data) && is_array($data['plugins'] ?? null) ? $data['plugins'] : [];
        $result = [];
        foreach ($plugins as $slug => $entry) {
            $state = is_array($entry) ? PluginState::fromArray((string) $slug, $entry) : null;
            if ($state !== null) {
                $result[$state->slug] = $state;
            }
        }

        return $result;
    }

    /** Hash of the file, part of the compiled container's signature. */
    public static function signature(Paths $paths): string
    {
        $file = self::path($paths);

        return is_file($file) ? (string) hash_file('sha256', $file) : 'none';
    }

    /**
     * @return array<string, PluginState>
     */
    public function all(): array
    {
        return self::read($this->paths);
    }

    /**
     * @param array<string, PluginState> $plugins
     */
    public function write(array $plugins): void
    {
        ksort($plugins);
        $data = ['plugins' => array_map(static fn(PluginState $state): array => $state->toArray(), $plugins)];
        $file = self::path($this->paths);
        $directory = dirname($file);
        if (!is_dir($directory) && !mkdir($directory, 0o750, true) && !is_dir($directory)) {
            throw new \RuntimeException('The extensions state directory could not be created.');
        }
        $temporary = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (file_put_contents($temporary, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n", LOCK_EX) === false || !rename($temporary, $file)) {
            @unlink($temporary);
            throw new \RuntimeException('The extensions state file could not be written.');
        }
    }
}
