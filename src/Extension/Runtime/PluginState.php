<?php

declare(strict_types=1);

namespace Cms\Extension\Runtime;

use Cms\Extension\Plugin\ManifestValidator;

/**
 * One active plugin as the state file records it.
 *
 * @internal
 */
final readonly class PluginState
{
    /**
     * @param array<string, string> $autoload namespace prefix => directory relative to the plugin
     * @param list<string> $capabilities granted capabilities
     */
    public function __construct(
        public string $slug,
        public string $version,
        public string $entry,
        public array $autoload,
        public array $capabilities,
    ) {}

    /**
     * @param array<mixed> $data
     */
    public static function fromArray(string $slug, array $data): ?self
    {
        if (!ManifestValidator::slugIsValid($slug) || !is_string($data['version'] ?? null) || !is_string($data['entry'] ?? null)) {
            return null;
        }
        $autoload = [];
        foreach (is_array($data['autoload'] ?? null) ? $data['autoload'] : [] as $namespace => $directory) {
            if (is_string($directory) && preg_match('/^(?:[A-Za-z0-9_-]+\/?)*$/D', $directory) === 1 && !str_contains($directory, '..')) {
                $autoload[(string) $namespace] = $directory;
            }
        }
        $capabilities = array_values(array_filter(is_array($data['capabilities'] ?? null) ? $data['capabilities'] : [], is_string(...)));

        return new self($slug, $data['version'], $data['entry'], $autoload, $capabilities);
    }

    /**
     * @return array{version: string, entry: string, autoload: array<string, string>, capabilities: list<string>}
     */
    public function toArray(): array
    {
        return ['version' => $this->version, 'entry' => $this->entry, 'autoload' => $this->autoload, 'capabilities' => $this->capabilities];
    }

    public function has(string $capability): bool
    {
        return in_array($capability, $this->capabilities, true);
    }
}
