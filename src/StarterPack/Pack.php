<?php

declare(strict_types=1);

namespace Cms\StarterPack;

/**
 * A starter pack read from extensions/starter-packs/{slug} and checked by
 * PackLoader (PLUGIN_DEVELOPMENT.md §9, ADR-029). Every section is plain
 * data: content keys are already checked, but values are validated again by
 * the services that create them.
 *
 * Content and term entries are `{key, ..., translations: {lang: {...}}}`;
 * references to earlier entries are `{"$ref": "key"}` objects.
 */
final readonly class Pack
{
    /**
     * @param array<string, string> $name by language
     * @param array<string, string> $description by language
     * @param non-empty-list<string> $languages enabled languages, default first
     * @param array{slug: string, required: bool, fallback: string} $theme slug '' for none
     * @param list<string> $requiredPlugins
     * @param list<string> $recommendedPlugins
     * @param list<array<string, mixed>> $types ContentTypeService input
     * @param list<array<string, mixed>> $taxonomies TaxonomyService input
     * @param list<array<string, mixed>> $fieldGroups FieldGroupService input
     * @param array<string, list<array<string, mixed>>> $terms by taxonomy key
     * @param list<array{key: string, file: string, alt: array<string, string>}> $media file is an absolute path inside the pack
     * @param list<array<string, mixed>> $content
     * @param list<array<string, mixed>> $samples
     * @param list<array<string, mixed>> $menus
     * @param array<string, array<string, list<mixed>>> $regions region => language => blocks
     * @param array{front_page: string, per_page: int} $reading front_page is a content key or ''
     */
    public function __construct(
        public string $slug,
        public string $version,
        public string $path,
        public array $name,
        public array $description,
        public array $languages,
        public string $defaultLanguage,
        public array $theme,
        public array $requiredPlugins,
        public array $recommendedPlugins,
        public array $types,
        public array $taxonomies,
        public array $fieldGroups,
        public array $terms,
        public array $media,
        public array $content,
        public array $samples,
        public array $menus,
        public array $regions,
        public array $reading,
    ) {}

    /** The pack's name in a language, falling back to English, then the slug. */
    public function nameIn(string $language): string
    {
        return $this->name[$language] ?? $this->name['en'] ?? $this->slug;
    }

    public function descriptionIn(string $language): string
    {
        return $this->description[$language] ?? $this->description['en'] ?? '';
    }

    /** The source tag set on the pack's content ("starter-pack:{slug}", plus ":sample" for sample content). */
    public function sourceTag(bool $sample): string
    {
        return 'starter-pack:' . $this->slug . ($sample ? ':sample' : '');
    }
}
