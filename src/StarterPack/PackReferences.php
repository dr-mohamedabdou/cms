<?php

declare(strict_types=1);

namespace Cms\StarterPack;

/**
 * UUIDs of what a pack has created so far, by key and language, so that
 * `{"$ref": "key"}` values can be replaced while the pack is applied.
 *
 * @internal
 */
final class PackReferences
{
    /** @var array<string, array<string, string>> key => language ('' for media) => UUID */
    private array $uuids = [];

    /** @var array<string, string> content key => translation group */
    private array $groups = [];

    public function set(string $key, string $language, string $uuid): void
    {
        $this->uuids[$key][$language] = $uuid;
    }

    public function setGroup(string $key, string $group): void
    {
        $this->groups[$key] = $group;
    }

    /**
     * The UUID of an entry in a language. With $fallback, an entry with no
     * translation in that language gives its first one (and media, which
     * have no language, always resolve).
     */
    public function get(string $key, string $language, bool $fallback = true): ?string
    {
        $byLanguage = $this->uuids[$key] ?? [];
        if (isset($byLanguage[$language])) {
            return $byLanguage[$language];
        }
        if (isset($byLanguage[''])) {
            return $byLanguage[''];
        }

        return $fallback && $byLanguage !== [] ? reset($byLanguage) : null;
    }

    public function group(string $key): ?string
    {
        return $this->groups[$key] ?? null;
    }

    /** Replaces every reference nested in a value with the UUID it names. */
    public function resolve(mixed $value, string $language): mixed
    {
        if (!is_array($value)) {
            return $value;
        }
        $key = PackState::ref($value);
        if ($key !== null) {
            return $this->get($key, $language) ?? '';
        }
        $resolved = [];
        foreach ($value as $index => $child) {
            $resolved[$index] = $this->resolve($child, $language);
        }

        return $resolved;
    }
}
