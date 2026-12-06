<?php

declare(strict_types=1);

namespace Cms\Content\Workflow;

use Cms\Content\Json;
use Cms\Database\Row;

/**
 * A workflow: states and the transitions between them (ADR-025). Each
 * transition names the states it leaves, the state it enters, the ability it
 * requires (`edit` or `publish`, resolved against ownership) and whether a
 * comment is required.
 */
final readonly class Workflow
{
    /**
     * @param array<string, string> $name
     * @param list<string> $states
     * @param array<string, Transition> $transitions
     */
    public function __construct(
        public int $id,
        public string $key,
        public array $name,
        public array $states,
        public string $initial,
        public array $transitions,
        public bool $isDefault,
    ) {}

    /**
     * @param array<string, mixed> $row
     */
    public static function fromRow(array $row): self
    {
        $definition = Json::decodeArray($row['definition'] ?? null);
        $states = array_values(array_filter(is_array($definition['states'] ?? null) ? $definition['states'] : [], 'is_string'));
        $transitions = [];
        foreach (is_array($definition['transitions'] ?? null) ? $definition['transitions'] : [] as $key => $data) {
            if (!is_string($key) || !is_array($data) || !is_string($data['to'] ?? null)) {
                continue;
            }
            $transitions[$key] = new Transition(
                $key,
                array_values(array_filter(is_array($data['from'] ?? null) ? $data['from'] : [], 'is_string')),
                $data['to'],
                ($data['requires'] ?? 'publish') === 'edit' ? Transition::EDIT : Transition::PUBLISH,
                ($data['comment'] ?? false) === true,
            );
        }

        return new self(
            Row::int($row, 'id'),
            Row::string($row, 'key'),
            Json::texts($row['name'] ?? null),
            $states,
            is_string($definition['initial'] ?? null) ? $definition['initial'] : 'draft',
            $transitions,
            Row::bool($row, 'is_default'),
        );
    }

    /**
     * Transitions that leave the state.
     *
     * @return array<string, Transition>
     */
    public function from(string $state): array
    {
        return array_filter($this->transitions, static fn(Transition $t): bool => in_array($state, $t->from, true));
    }

    public function name(string $locale): string
    {
        return Json::pick($this->name, $locale, $this->key);
    }
}
