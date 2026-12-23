<?php

declare(strict_types=1);

namespace Cms\StarterPack;

/**
 * What applying a pack did: counts of what was created, and notes about
 * what was skipped or is missing (translation keys with parameters).
 */
final class PackReport
{
    /** @var array<string, int> */
    public array $created = [
        'types' => 0,
        'taxonomies' => 0,
        'field_groups' => 0,
        'terms' => 0,
        'media' => 0,
        'content' => 0,
        'samples' => 0,
        'menus' => 0,
        'regions' => 0,
    ];

    /** @var list<array{key: string, params: array<string, string>}> */
    public array $notes = [];

    public function count(string $what, int $by = 1): void
    {
        $this->created[$what] = ($this->created[$what] ?? 0) + $by;
    }

    /**
     * @param array<string, string> $params
     */
    public function note(string $key, array $params = []): void
    {
        $note = ['key' => $key, 'params' => $params];
        if (in_array($note, $this->notes, true)) {
            return;
        }
        $this->notes[] = $note;
    }

    /**
     * @return array{created: array<string, int>, notes: list<array{key: string, params: array<string, string>}>}
     */
    public function toArray(): array
    {
        return ['created' => $this->created, 'notes' => $this->notes];
    }
}
