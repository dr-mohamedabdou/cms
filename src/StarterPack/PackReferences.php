<?php

declare(strict_types=1);

namespace Cms\StarterPack;

/**
 * UUIDs of what a pack has created so far, by key and language, so that
 * `{"$ref": "key"}` values can be replaced while the pack is applied, and
 * `{"$date": "+14 days 10:00"}` values with a local date and time counted
 * from $today (the site's current day), and `{"$day": "+60 days"}` values
 * with a local calendar date.
 *
 * @internal
 */
final class PackReferences
{
    /** @var array<string, array<string, string>> key => language ('' for media) => UUID */
    private array $uuids = [];

    /** @var array<string, string> content key => translation group */
    private array $groups = [];

    /** @param \DateTimeImmutable $today the current time in the site's time zone */
    public function __construct(private readonly \DateTimeImmutable $today) {}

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
        if (count($value) === 1 && is_string($value['$date'] ?? null)) {
            return $this->date($value['$date']);
        }
        if (count($value) === 1 && is_string($value['$day'] ?? null)) {
            return $this->today->setTime(0, 0)->modify((int) $value['$day'] . ' days')->format('Y-m-d');
        }
        $resolved = [];
        foreach ($value as $index => $child) {
            $resolved[$index] = $this->resolve($child, $language);
        }

        return $resolved;
    }

    /** A `$date` value as local "Y-m-d\TH:i", as date and time fields take it. */
    private function date(string $value): string
    {
        $today = $this->today->setTime(0, 0);
        [$days, $time] = array_pad(explode(' ', preg_replace('/ days?/', '', $value) ?? '', 2), 2, '00:00');
        [$hour, $minute] = array_map(intval(...), explode(':', $time));

        return $today->modify($days . ' days')->setTime($hour, $minute)->format('Y-m-d\TH:i');
    }
}
