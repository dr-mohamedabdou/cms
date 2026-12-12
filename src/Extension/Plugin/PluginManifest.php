<?php

declare(strict_types=1);

namespace Cms\Extension\Plugin;

/**
 * A validated plugin.json (PLUGIN_DEVELOPMENT.md §3).
 *
 * @internal
 */
final readonly class PluginManifest
{
    /**
     * @param array<string, string> $name locale => text
     * @param array<string, string> $description locale => text
     * @param array<string, string> $requiredPlugins slug => constraint
     * @param array<string, string> $autoload namespace prefix (with trailing "\") => directory relative to the plugin
     * @param list<string> $capabilities
     * @param array<string, mixed> $raw the decoded manifest
     */
    public function __construct(
        public string $slug,
        public string $path,
        public array $name,
        public array $description,
        public string $version,
        public string $type,
        public string $requiresCms,
        public string $requiresPhp,
        public array $requiredPlugins,
        public array $autoload,
        public string $entry,
        public array $capabilities,
        public string $license,
        public string $author,
        public array $raw,
    ) {}

    public function label(string $locale): string
    {
        return $this->name[$locale] ?? $this->name['en'] ?? (array_values($this->name)[0] ?? $this->slug);
    }

    public function summary(string $locale): string
    {
        return $this->description[$locale] ?? $this->description['en'] ?? (array_values($this->description)[0] ?? '');
    }

    /** "acme-notes" → "acme_notes", for table prefixes and Twig function names. */
    public static function underscored(string $slug): string
    {
        return str_replace('-', '_', $slug);
    }
}
