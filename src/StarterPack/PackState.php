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

    /** A term created only with a plugin (ADR-040), under the same rule. */
    public const string OPTIONAL_TERM = 'optional_term';

    /** The kind an entry has when it needs a plugin. */
    private const array OPTIONAL_KINDS = [self::CONTENT => self::OPTIONAL, self::TERM => self::OPTIONAL_TERM];

    /** `{"$date": "+14 days 10:00"}`: days from the day the pack is applied, and a local time. */
    public const string DATE = '/^[+-]\d{1,3} days?(?: (?:[01]\d|2[0-3]):[0-5]\d)?$/D';

    /** `{"$day": "+60 days"}`: a calendar date (`YYYY-MM-DD`) counted from the day the pack is applied, for date fields. */
    public const string DAY = '/^[+-]\d{1,3} days?$/D';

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
        if (in_array($kind, self::OPTIONAL_KINDS, true) && $plugin !== null) {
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
        if (array_key_exists('$day', $value)) {
            if (count($value) !== 1 || !is_string($value['$day']) || preg_match(self::DAY, $value['$day']) !== 1) {
                throw new ExtensionException('packs.error.entry', ['key' => $where, 'field' => '$day']);
            }

            return;
        }
        if (array_key_exists('$ref', $value)) {
            $key = self::ref($value);
            $kind = $key === null ? null : $this->kind($key);
            $base = $kind === null ? null : array_search($kind, self::OPTIONAL_KINDS, true);
            if ($key === null || $kind === null || (is_string($base) && !$this->sharesPlugin($key, $base, $plugin))) {
                throw new ExtensionException('packs.error.ref', ['key' => $where, 'ref' => $key ?? '']);
            }

            return;
        }
        foreach ($value as $child) {
            $this->checkRefs($child, $where, $depth + 1, $plugin);
        }
    }

    /**
     * Whether an optional entry may be referenced as content or a term by
     * an entry of a plugin: both are skipped together when the plugin is
     * not active.
     */
    private function sharesPlugin(string $key, string $kind, ?string $plugin): bool
    {
        $optional = self::OPTIONAL_KINDS[$kind] ?? null;

        return $optional !== null && $plugin !== null && $this->kind($key) === $optional && ($this->plugins[$key] ?? null) === $plugin;
    }
}
