<?php

declare(strict_types=1);

namespace Cms\StarterPack;

use Cms\Content\ContentService;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Schema\FieldGroupService;
use Cms\Content\Schema\TaxonomyService;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Taxonomy\TermService;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Site\SiteContext;
use Cms\Database\Connection;
use Cms\Extension\ExtensionException;
use Cms\Extension\ExtensionRecord;
use Cms\Extension\ExtensionRepository;
use Cms\I18n\LanguageRepository;
use Cms\I18n\LanguageService;
use Cms\Media\MediaService;
use Cms\Menus\MenuRepository;
use Cms\Menus\MenuService;
use Cms\Menus\RegionService;
use Cms\Routing\ReadingSettingsService;
use Cms\Theme\ThemeRegistry;
use Cms\Theme\ThemeService;
use Psr\Clock\ClockInterface;

/**
 * Applies a pack through the public services (ADR-029), so validation,
 * permissions and audit logging apply to everything it creates. Media are
 * uploaded first and removed again if anything later fails; the rest runs
 * in one transaction. Schema entries (types, taxonomies, field groups) and
 * menus that already exist are kept and reported, not replaced.
 *
 * @internal
 */
final readonly class PackApplier
{
    public function __construct(
        private LanguageService $languageService,
        private LanguageRepository $languages,
        private ThemeRegistry $themes,
        private ThemeService $themeService,
        private ContentTypeService $typeService,
        private ContentTypeRepository $types,
        private TaxonomyService $taxonomyService,
        private TaxonomyRepository $taxonomies,
        private FieldGroupService $fieldGroupService,
        private FieldGroupRepository $fieldGroups,
        private TermService $terms,
        private MediaService $media,
        private ContentService $content,
        private ContentItemRepository $items,
        private WorkflowService $workflow,
        private MenuService $menus,
        private MenuRepository $menuRecords,
        private RegionService $regions,
        private ReadingSettingsService $reading,
        private ExtensionRepository $extensions,
        private Connection $db,
        private ClockInterface $clock,
        private SiteContext $site,
    ) {}

    /**
     * Checks what the pack needs before anything is changed: its languages
     * exist, a required theme and the required plugins are present.
     *
     * @throws ExtensionException
     */
    public function check(Pack $pack, PackReport $report): string
    {
        foreach ($pack->languages as $language) {
            if ($this->languages->find($language) === null) {
                throw new ExtensionException('packs.error.language_missing', ['language' => $language]);
            }
        }
        $active = array_keys(array_filter($this->extensions->all('plugin'), static fn($record): bool => $record->isActive()));
        foreach ($pack->requiredPlugins as $plugin) {
            if (!in_array($plugin, $active, true)) {
                throw new ExtensionException('packs.error.plugin_required', ['plugin' => $plugin]);
            }
        }
        foreach ($pack->recommendedPlugins as $plugin) {
            if (!in_array($plugin, $active, true)) {
                $report->note('packs.note.plugin_missing', ['plugin' => $plugin]);
            }
        }
        $theme = $pack->theme['slug'];
        if ($theme === '') {
            return $this->themes->activeSlug();
        }
        if ($this->themes->chain($theme) !== null) {
            return $theme;
        }
        if ($pack->theme['required']) {
            throw new ExtensionException('packs.error.theme_required', ['theme' => $theme]);
        }
        $fallback = $pack->theme['fallback'];
        $report->note('packs.note.theme_missing', ['theme' => $theme]);

        return $fallback !== '' && $this->themes->chain($fallback) !== null ? $fallback : $this->themes->activeSlug();
    }

    /**
     * @throws ExtensionException when the pack cannot be applied
     * @throws \Throwable from a service; nothing is kept
     */
    public function apply(Pack $pack, bool $samples, PackReport $report, ?int $appliedBy, \DateTimeImmutable $now): void
    {
        $theme = $this->check($pack, $report);
        $refs = new PackReferences($this->clock->now()->setTimezone(new \DateTimeZone($this->site->timezone)));
        $uploaded = [];
        try {
            foreach ($pack->media as $entry) {
                $uploaded[] = $this->upload($entry, $refs);
                $report->count('media');
            }
            $this->db->transaction(function () use ($pack, $samples, $report, $refs, $theme, $appliedBy, $now): void {
                $this->configureLanguages($pack);
                if ($theme !== $this->themes->activeSlug()) {
                    $this->themeService->activate($theme);
                }
                $this->schema($pack, $report);
                $this->createTerms($pack, $refs, $report);
                $this->createContent($pack, $pack->content, false, $refs, $report);
                if ($samples) {
                    $this->createContent($pack, $pack->samples, true, $refs, $report);
                }
                $this->createMenus($pack, $theme, $refs, $report);
                $this->saveRegions($pack, $theme, $refs, $report);
                $this->saveReading($pack, $refs, $report);
                $this->record($pack, $samples, $appliedBy, $now);
            });
        } catch (\Throwable $e) {
            foreach ($uploaded as $uuid) {
                try {
                    $this->media->delete($uuid);
                } catch (\Throwable) {
                    // Best effort: the upload is already gone or cannot be removed.
                }
            }

            throw $e;
        }
    }

    /**
     * Enables the pack's languages next to those already enabled. The site's
     * default language (chosen in the installer) is kept when the pack has
     * content in it; otherwise the pack's default becomes the default.
     */
    private function configureLanguages(Pack $pack): void
    {
        $enabled = array_map(static fn($language): string => $language->code, $this->languages->enabled());
        $current = $this->languages->default()?->code;
        $default = $current !== null && in_array($current, $pack->languages, true) ? $current : $pack->defaultLanguage;
        $this->languageService->configure(array_values(array_unique([...$pack->languages, ...$enabled])), $default);
        $this->languages->forget();
    }

    /**
     * The extensions row: the record that the pack was applied. Nothing
     * reads the pack at runtime.
     */
    private function record(Pack $pack, bool $samples, ?int $appliedBy, \DateTimeImmutable $now): void
    {
        $manifest = json_encode(['slug' => $pack->slug, 'version' => $pack->version, 'name' => $pack->name, 'samples' => $samples], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $this->extensions->insert([
            'type' => 'starter_pack',
            'slug' => $pack->slug,
            'version' => $pack->version,
            'status' => ExtensionRecord::APPLIED,
            'manifest' => $manifest,
            'manifest_hash' => (string) hash_file('sha256', $pack->path . '/pack.json'),
            'permissions_requested' => '[]',
            'permissions_granted' => '[]',
            'installed_by' => $appliedBy,
            'installed_at' => $now,
            'updated_at' => $now,
        ]);
    }

    /**
     * @param array{key: string, file: string, alt: array<string, string>} $entry
     */
    private function upload(array $entry, PackReferences $refs): string
    {
        $temporary = tempnam(sys_get_temp_dir(), 'cms-pack-');
        if ($temporary === false || !copy($entry['file'], $temporary)) {
            throw new ExtensionException('packs.error.file', ['file' => basename($entry['file'])]);
        }
        $item = $this->media->upload($temporary, basename($entry['file']));
        if ($entry['alt'] !== []) {
            $texts = [];
            foreach ($entry['alt'] as $language => $alt) {
                $texts[$language] = ['alt' => $alt];
            }
            $this->media->update($item->uuid, ['texts' => $texts]);
        }
        $refs->set($entry['key'], '', $item->uuid);

        return $item->uuid;
    }

    private function schema(Pack $pack, PackReport $report): void
    {
        $source = 'starter_pack:' . $pack->slug;
        foreach ($pack->types as $input) {
            $key = is_string($input['key'] ?? null) ? $input['key'] : '';
            if ($this->types->find($key) !== null) {
                $report->note('packs.note.type_exists', ['type' => $key]);

                continue;
            }
            $this->typeService->create($input, $source);
            $report->count('types');
        }
        foreach ($pack->taxonomies as $input) {
            $key = is_string($input['key'] ?? null) ? $input['key'] : '';
            if ($this->taxonomies->find($key) !== null) {
                $report->note('packs.note.taxonomy_exists', ['taxonomy' => $key]);

                continue;
            }
            $this->taxonomyService->create($input, $source);
            $report->count('taxonomies');
        }
        foreach ($pack->fieldGroups as $input) {
            $key = is_string($input['key'] ?? null) ? $input['key'] : '';
            if ($this->fieldGroups->find($key) !== null) {
                $report->note('packs.note.field_group_exists', ['group' => $key]);

                continue;
            }
            $this->fieldGroupService->create($input);
            $report->count('field_groups');
        }
    }

    private function createTerms(Pack $pack, PackReferences $refs, PackReport $report): void
    {
        $active = array_keys(array_filter($this->extensions->all('plugin'), static fn($record): bool => $record->isActive()));
        foreach ($pack->terms as $taxonomy => $entries) {
            foreach ($entries as $entry) {
                $plugin = $entry['plugin'] ?? null;
                if (is_string($plugin) && !in_array($plugin, $active, true)) {
                    // Categories of a module the site does not run (ADR-040).
                    $report->note('packs.note.plugin_content_skipped', ['plugin' => $plugin]);

                    continue;
                }
                $key = self::string($entry['key'] ?? null);
                $first = null;
                foreach ($this->ordered($pack, $entry) as $language => $values) {
                    $input = $values;
                    $parent = PackState::ref($entry['parent'] ?? null);
                    if ($parent !== null) {
                        $input['parent'] = $refs->get($parent, $language) ?? '';
                    }
                    $term = $this->terms->create($taxonomy, $language, $input, $first);
                    $first ??= $term->uuid;
                    $refs->set($key, $language, $term->uuid);
                    $report->count('terms');
                }
            }
        }
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    private function createContent(Pack $pack, array $entries, bool $sample, PackReferences $refs, PackReport $report): void
    {
        $active = array_keys(array_filter($this->extensions->all('plugin'), static fn($record): bool => $record->isActive()));
        foreach ($entries as $entry) {
            $key = self::string($entry['key'] ?? null);
            $type = self::string($entry['type'] ?? null);
            $plugin = $entry['plugin'] ?? null;
            if (is_string($plugin) && !in_array($plugin, $active, true)) {
                // Content for a module the site does not run (an event without the events module); the note is given once.
                $report->note('packs.note.plugin_content_skipped', ['plugin' => $plugin]);

                continue;
            }
            $first = null;
            foreach ($this->ordered($pack, $entry) as $language => $values) {
                $input = $this->itemInput($entry, $values, $language, $refs);
                if ($first === null) {
                    $item = $this->content->create($type, $language, $input);
                    $first = $item;
                } else {
                    $translation = $this->content->translate($first->uuid, $language);
                    $item = $this->content->save($translation->uuid, $input + ['revision' => $translation->revisionCount]);
                }
                $this->items->update($item->id, ['source_tag' => $pack->sourceTag($sample)]);
                if (($entry['status'] ?? 'published') === 'published') {
                    $item = $this->workflow->apply($item->uuid, 'publish');
                }
                $refs->set($key, $language, $item->uuid);
                $refs->setGroup($key, $item->translationGroup);
                $report->count($sample ? 'samples' : 'content');
            }
        }
    }

    /**
     * @param array<string, mixed> $entry
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function itemInput(array $entry, array $values, string $language, PackReferences $refs): array
    {
        $input = [];
        foreach (['title', 'slug', 'excerpt', 'blocks', 'fields', 'seo'] as $field) {
            if (array_key_exists($field, $values)) {
                $input[$field] = $refs->resolve($values[$field], $language);
            }
        }
        foreach (['menu_order', 'template'] as $field) {
            if (array_key_exists($field, $entry) && (is_string($entry[$field]) || is_int($entry[$field]))) {
                $input[$field] = (string) $entry[$field];
            }
        }
        $parent = PackState::ref($entry['parent'] ?? null);
        if ($parent !== null) {
            $input['parent'] = $refs->get($parent, $language, false) ?? '';
        }
        if (is_array($entry['terms'] ?? null)) {
            $terms = [];
            foreach ($entry['terms'] as $taxonomy => $list) {
                $terms[(string) $taxonomy] = array_values(array_filter(
                    array_map(static fn(mixed $ref): ?string => $refs->get(PackState::ref($ref) ?? '', $language, false), is_array($list) ? $list : []),
                    is_string(...),
                ));
            }
            $input['terms'] = $terms;
        }

        return $input;
    }

    private function createMenus(Pack $pack, string $theme, PackReferences $refs, PackReport $report): void
    {
        $locations = $this->themes->chain($theme)?->menuLocations() ?? [];
        $active = array_keys(array_filter($this->extensions->all('plugin'), static fn($record): bool => $record->isActive()));
        foreach ($pack->menus as $menu) {
            $key = self::string($menu['key'] ?? null);
            /** @var array<string, string> $names */
            $names = is_array($menu['name'] ?? null) ? $menu['name'] : [];
            $location = is_string($menu['location'] ?? null) ? $menu['location'] : '';
            if ($location !== '' && !array_key_exists($location, $locations)) {
                $report->note('packs.note.location_missing', ['location' => $location]);
                $location = '';
            }
            $first = null;
            foreach ($pack->languages as $language) {
                if (!isset($names[$language])) {
                    continue;
                }
                if ($this->menuRecords->keyTaken($key, $language, null)) {
                    $report->note('packs.note.menu_exists', ['menu' => $key, 'language' => $language]);

                    continue;
                }
                $record = $this->menus->create($language, ['key' => $key, 'name' => $names[$language]], $first);
                if ($first !== null) {
                    // A translation starts as a copy of the first menu; the pack lists its own items.
                    foreach (array_reverse($this->menuRecords->items($record->id)) as $copied) {
                        $this->menus->deleteItem($copied->uuid);
                    }
                }
                $first ??= $record->uuid;
                $this->addItems($record->uuid, is_array($menu['items'] ?? null) ? $menu['items'] : [], $language, null, $refs, $active);
                if ($location !== '') {
                    $this->menus->assign($theme, $location, $language, $record->uuid);
                }
                $report->count('menus');
            }
        }
    }

    /**
     * @param array<mixed> $items
     * @param list<string> $active the active plugins: an item that needs another one is left out, with its children
     */
    private function addItems(string $menu, array $items, string $language, ?string $parent, PackReferences $refs, array $active): void
    {
        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $plugin = $item['plugin'] ?? null;
            if (is_string($plugin) && !in_array($plugin, $active, true)) {
                continue;
            }
            $type = self::string($item['type'] ?? null);
            $input = ['type' => $type, 'audience' => 'all'];
            if ($parent !== null) {
                $input['parent'] = $parent;
            }
            if ($type === 'content' || $type === 'term') {
                // A link to content or a term that has no translation in this language is left out.
                $target = $refs->get(PackState::ref($item['target'] ?? null) ?? '', $language, false);
                if ($target === null) {
                    continue;
                }
                $input['target'] = $target;
            } elseif ($type === 'archive') {
                $input['target'] = $item['target'] ?? '';
            }
            foreach (['url', 'label'] as $field) {
                $value = self::text($item[$field] ?? null, $language);
                if ($value !== null) {
                    $input[$field] = $value;
                }
            }
            if (in_array($type, ['url', 'label'], true) && ($input['label'] ?? '') === '') {
                continue;
            }
            $added = $this->menus->addItem($menu, $input);
            if (is_array($item['children'] ?? null)) {
                $this->addItems($menu, $item['children'], $language, $added->uuid, $refs, $active);
            }
        }
    }

    private function saveRegions(Pack $pack, string $theme, PackReferences $refs, PackReport $report): void
    {
        $available = $this->themes->chain($theme)?->regions() ?? [];
        foreach ($pack->regions as $region => $languages) {
            if (!array_key_exists($region, $available)) {
                $report->note('packs.note.region_missing', ['region' => $region]);

                continue;
            }
            foreach ($languages as $language => $blocks) {
                $resolved = $refs->resolve($blocks, $language);
                $this->regions->save($theme, $region, $language, $resolved, array_fill(0, count($blocks), 'all'));
                $report->count('regions');
            }
        }
    }

    private function saveReading(Pack $pack, PackReferences $refs, PackReport $report): void
    {
        $front = $pack->reading['front_page'];
        $group = $front === '' ? null : $refs->group($front);
        if ($front !== '' && $group === null) {
            $report->note('packs.note.front_page_missing');
        }
        $current = $this->reading->current();
        $this->reading->save($group ?? $current['front_page'], (string) $pack->reading['per_page'], $current['prefix_default_language']);
    }

    /**
     * An entry's translations, the pack's default language first.
     *
     * @param array<string, mixed> $entry
     *
     * @return array<string, array<string, mixed>>
     */
    private function ordered(Pack $pack, array $entry): array
    {
        $translations = is_array($entry['translations'] ?? null) ? $entry['translations'] : [];
        $ordered = [];
        foreach ($pack->languages as $language) {
            if (is_array($translations[$language] ?? null)) {
                /** @var array<string, mixed> $values */
                $values = $translations[$language];
                $ordered[$language] = $values;
            }
        }

        return $ordered;
    }

    private static function string(mixed $value): string
    {
        return is_string($value) ? $value : '';
    }

    /** A text given once, or per language. */
    private static function text(mixed $value, string $language): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        return is_array($value) && is_string($value[$language] ?? null) ? $value[$language] : null;
    }

}
