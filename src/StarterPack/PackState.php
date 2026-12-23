<?php

declare(strict_types=1);

namespace Cms\StarterPack;

use Cms\Extension\ExtensionException;

/**
 * The keys a pack has defined so far, while PackLoader reads it in order:
 * a reference may only point to an entry defined before it.
 *
 * @internal
 */
final class PackState
{
    public const string CONTENT = 'content';
    public const string TERM = 'term';
    public const string MEDIA = 'media';

    /** Content shown only with a plugin: only entries of the same plugin may refer to it. */
    public const string OPTIONAL = 'optional';

    /** `{"$date": "+14 days 10:00"}`: days from the day the pack is applied, and a local time. */
    public const string DATE = '/^[+-]\d{1,3} days?(?: (?:[01]\d|2[0-3]):[0-5]\d)?$/D';

    /** @var array<string, string> key => kind */
    private array $keys = [];

    /** @var array<string, string> optional key => plugin slug */
    private array $plugins = [];

    /**
     * @param non-empty-list<string> $languages
     */
    public function __construct(public readonly array $languages) {}

    /** The key of a `{"$ref": "key"}` object, or null for any other value. */
    public static function ref(mixed $value): ?string
    {
        return is_array($value) && count($value) === 1 && is_string($value['$ref'] ?? null) ? $value['$ref'] : null;
    }

    public function define(string $key, string $kind, ?string $plugin = null): void
    {
        $this->keys[$key] = $kind;
        if ($kind === self::OPTIONAL && $plugin !== null) {
            $this->plugins[$key] = $plugin;
        }
    }

    public function kind(string $key): ?string
    {
        return $this->keys[$key] ?? null;
    }

    /**
     * A reference to an earlier entry of a kind.
     *
     * @throws ExtensionException
     */
    public function requireRef(mixed $value, string $where, string $kind, ?string $plugin = null): string
    {
        $key = self::ref($value);
        if ($key === null || ($this->kind($key) !== $kind && !$this->sharesPlugin($key, $kind, $plugin))) {
            throw new ExtensionException('packs.error.ref', ['key' => $where, 'ref' => $key ?? '']);
        }

        return $key;
    }

    /**
     * Checks every reference nested in a value (blocks, fields, SEO).
     *
     * @throws ExtensionException
     */
    public function checkRefs(mixed $value, string $where, int $depth = 0, ?string $plugin = null): void
    {
        if (!is_array($value)) {
            return;
        }
        if ($depth > 32) {
            throw new ExtensionException('packs.error.entry', ['key' => $where, 'field' => 'depth']);
        }
        if (array_key_exists('$date', $value)) {
            if (count($value) !== 1 || !is_string($value['$date']) || preg_match(self::DATE, $value['$date']) !== 1) {
                throw new ExtensionException('packs.error.entry', ['key' => $where, 'field' => '$date']);
            }

            return;
        }
        if (array_key_exists('$ref', $value)) {
            $key = self::ref($value);
            if ($key === null || $this->kind($key) === null || ($this->kind($key) === self::OPTIONAL && !$this->sharesPlugin($key, self::CONTENT, $plugin))) {
                throw new ExtensionException('packs.error.ref', ['key' => $where, 'ref' => $key ?? '']);
            }

            return;
        }
        foreach ($value as $child) {
            $this->checkRefs($child, $where, $depth + 1, $plugin);
        }
    }

    /**
     * Whether an optional entry may be referenced as content by an entry of
     * a plugin: both are skipped together when the plugin is not active.
     */
    private function sharesPlugin(string $key, string $kind, ?string $plugin): bool
    {
        return $kind === self::CONTENT && $plugin !== null && $this->kind($key) === self::OPTIONAL && ($this->plugins[$key] ?? null) === $plugin;
    }
}
