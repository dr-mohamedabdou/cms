<?php

declare(strict_types=1);

namespace Cms\Content;

use Cms\Auth\Password\PasswordHasher;
use Cms\Content\Block\BlockTreeNormalizer;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Field\FieldNormalizer;
use Cms\Content\Html\HtmlBlockGuard;
use Cms\Content\Item\ContentIndexer;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Item\Revision;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Seo\ItemSeo;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Contracts\Audit\AuditLoggerInterface;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\Content\FieldDefinition;
use Cms\Contracts\Event\DomainEvent;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Foundation\Uid\IdGenerator;
use Cms\I18n\LanguageRepository;
use Psr\Clock\ClockInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * Creates and edits content items (ADR-025). Every save that changes the
 * title, excerpt, fields or blocks writes a new, immutable revision that
 * becomes the working copy; the published copy
 * changes only through the workflow. Saves use optimistic locking: input
 * `revision` must name the latest revision number.
 *
 * Input keys (all optional on save, where a missing key keeps the current
 * value): title, slug, excerpt, fields, blocks, parent (UUID), menu_order,
 * template, terms (taxonomy key => term UUIDs), publish_at and unpublish_at
 * (local `YYYY-MM-DDTHH:MM`), visibility, visibility_roles (role slugs),
 * password, note, seo (title, description, noindex, nofollow, image: a
 * public image UUID; routable types only, ADR-028).
 */
final readonly class ContentService
{
    public const int MAX_EXCERPT = 1000;
    public const array VISIBILITIES = ['public', 'private', 'roles', 'password'];

    public function __construct(
        private ContentTypeRepository $types,
        private ContentItemRepository $items,
        private RevisionRepository $revisions,
        private FieldGroupRepository $fieldGroups,
        private FieldNormalizer $fields,
        private BlockTreeNormalizer $blocks,
        private TaxonomyRepository $taxonomies,
        private LanguageRepository $languages,
        private ContentIndexer $indexer,
        private ContentAccess $access,
        private AuditLoggerInterface $audit,
        private Connection $db,
        private IdGenerator $ids,
        private ClockInterface $clock,
        private SiteContext $site,
        private PasswordHasher $hasher,
        private ItemSeoRepository $seo,
        private EventDispatcherInterface $events,
        private HtmlBlockGuard $htmlGuard,
    ) {}

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function create(string $typeKey, string $language, array $input, ?\DateTimeZone $timezone = null): ContentItem
    {
        $type = $this->type($typeKey);
        $this->access->assertCreate($type);
        if ($this->languages->find($language) === null) {
            throw ValidationException::single('language', 'validation.language.unknown');
        }

        return $this->insert($type, $language, $this->ids->uuidBytes(), $input, $timezone ?? $this->timezone(), 'content.created');
    }

    /**
     * @param array<string, mixed> $input
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function save(string $uuid, array $input, ?\DateTimeZone $timezone = null): ContentItem
    {
        return $this->update($uuid, $input, $timezone ?? $this->timezone(), []);
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array<mixed>> $htmlBaseline blocks whose html blocks may be kept besides the current ones (ADR-032)
     */
    private function update(string $uuid, array $input, \DateTimeZone $timezone, array $htmlBaseline): ContentItem
    {
        $item = $this->db->transaction(function () use ($uuid, $input, $timezone, $htmlBaseline): ContentItem {
            $item = $this->items->findByUuid($uuid, true) ?? throw ValidationException::single('item', 'validation.content.item');
            $type = $this->typeOf($item);
            $this->access->assertEdit($type, $item);
            if ($item->isTrashed()) {
                throw ValidationException::single('item', 'validation.content.trashed');
            }
            $base = $input['revision'] ?? null;
            if (!is_numeric($base) || (int) $base !== $item->revisionCount) {
                throw ValidationException::single('revision', 'validation.content.conflict');
            }
            $current = $this->currentRevision($item);
            [$itemValues, $revision, $termIds, $roleIds, $seo] = $this->normalize($type, $item->language, $input, $item, $current, $timezone, [...($current->blocks ?? []), ...$htmlBaseline]);
            $unchanged = $current !== null && $current->title === $revision['title'] && $current->excerpt === $revision['excerpt']
                && Json::same($current->fields, $revision['fields']) && Json::same($current->blocks, $revision['blocks']);
            if ($unchanged) {
                // Nothing in the revision changed: keep the working revision, store only item properties.
                $this->items->update($item->id, $itemValues + ['updated_at' => $this->clock->now()]);
            } else {
                $revisionId = $this->writeRevision($item->id, $item->revisionCount + 1, $revision);
                $this->items->update($item->id, $itemValues + [
                    'title' => $revision['title'],
                    'current_revision_id' => $revisionId,
                    'revision_count' => $item->revisionCount + 1,
                    'updated_at' => $this->clock->now(),
                ]);
            }
            $this->storeAssignments($item->id, $termIds, $roleIds);
            if ($seo !== null) {
                $this->seo->save($item->id, $seo);
            }
            $saved = $this->items->findById($item->id) ?? throw new \LogicException('The item vanished.');
            // The live revision may be unchanged, but listeners also follow the working one.
            $this->indexer->index($saved);
            $this->syncSharedFields($saved, $revision['fields']);

            return $saved;
        });
        $this->audit->record('content.updated', 'content', $item->uuid, ['type' => $item->typeKey, 'language' => $item->language, 'revision' => $item->revisionCount]);
        $this->events->dispatch(self::savedEvent($item));

        return $item;
    }

    /**
     * Creates a draft translation of an item in another language, in the
     * same translation group, copying the working revision.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function translate(string $uuid, string $language): ContentItem
    {
        $source = $this->require($uuid);
        $type = $this->typeOf($source);
        $this->access->assertCreate($type);
        if ($this->languages->find($language) === null) {
            throw ValidationException::single('language', 'validation.language.unknown');
        }
        if (isset($this->items->translations($source->translationGroup)[$language])) {
            throw ValidationException::single('language', 'validation.content.translation_exists');
        }
        $revision = $this->currentRevision($source);
        $parent = '';
        if ($source->parentUuid !== null) {
            $sourceParent = $this->items->findByUuid($source->parentUuid);
            $parent = $sourceParent === null ? '' : ($this->items->translations($sourceParent->translationGroup)[$language] ?? null)->uuid ?? '';
        }
        $input = [
            'title' => $revision->title ?? $source->title,
            'slug' => $source->slug,
            'excerpt' => $revision->excerpt ?? '',
            'fields' => $revision->fields ?? [],
            'blocks' => $revision->blocks ?? [],
            'parent' => $parent,
            'menu_order' => $source->menuOrder,
            'template' => $source->template ?? '',
            'note' => 'translated',
        ];

        return $this->insert($type, $language, IdGenerator::uuidToBytes($source->translationGroup), $input, new \DateTimeZone('UTC'), 'content.translated', $source);
    }

    /**
     * Writes a new revision with the content of an older one.
     *
     * @throws ValidationException
     * @throws AuthorizationException
     */
    public function restoreRevision(string $uuid, string $revisionUuid): ContentItem
    {
        $item = $this->require($uuid);
        $revision = $this->revisions->findByUuid($item->id, $revisionUuid) ?? throw ValidationException::single('revision', 'validation.content.revision');

        // The older revision's html blocks were stored before: restoring them is not adding HTML (ADR-032).
        $restored = $this->update($uuid, [
            'revision' => $item->revisionCount,
            'title' => $revision->title,
            'excerpt' => $revision->excerpt,
            'fields' => $revision->fields,
            'blocks' => $revision->blocks,
            'note' => 'restored:' . $revision->number,
        ], new \DateTimeZone('UTC'), $revision->blocks);
        $this->audit->record('content.revision_restored', 'content', $item->uuid, ['revision' => $revision->number]);

        return $restored;
    }

    /**
     * @throws ValidationException when there is no such item
     * @throws AuthorizationException
     */
    public function require(string $uuid): ContentItem
    {
        $this->access->assertView();

        return $this->items->findByUuid($uuid) ?? throw ValidationException::single('item', 'validation.content.item');
    }

    public function type(string $key): ContentType
    {
        return $this->types->find($key) ?? throw ValidationException::single('type', 'validation.content.type');
    }

    public function typeOf(ContentItem $item): ContentType
    {
        return $this->types->findById($item->typeId) ?? throw new \LogicException('An item without a type.');
    }

    public function currentRevision(ContentItem $item): ?Revision
    {
        return $item->currentRevisionId === null ? null : $this->revisions->find($item->currentRevisionId);
    }

    /**
     * @param array<string, mixed> $input
     */
    private function insert(ContentType $type, string $language, string $group, array $input, \DateTimeZone $timezone, string $action, ?ContentItem $source = null): ContentItem
    {
        // A translation copies its source's html blocks, which are not new HTML (ADR-032).
        $htmlBaseline = $source === null ? [] : ($this->currentRevision($source)->blocks ?? []);
        $item = $this->db->transaction(function () use ($type, $language, $group, $input, $timezone, $htmlBaseline): ContentItem {
            [$itemValues, $revision, $termIds, $roleIds, $seo] = $this->normalize($type, $language, $input, null, null, $timezone, $htmlBaseline);
            $now = $this->clock->now();
            $user = $this->access->currentUserId();
            $id = $this->items->insert($itemValues + [
                'uuid' => $this->ids->uuidBytes(),
                'content_type_id' => $type->id,
                'language_code' => $language,
                'translation_group_uuid' => $group,
                'title' => $revision['title'],
                'status' => ContentStatus::DRAFT,
                'author_id' => $user,
                'owner_id' => $user,
                'revision_count' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $revisionId = $this->writeRevision($id, 1, $revision);
            $this->items->update($id, ['current_revision_id' => $revisionId]);
            $this->storeAssignments($id, $termIds, $roleIds);
            if ($seo !== null) {
                $this->seo->save($id, $seo);
            }
            $item = $this->items->findById($id) ?? throw new \LogicException('The item was not stored.');
            $this->indexer->index($item);

            return $item;
        });
        $this->audit->record($action, 'content', $item->uuid, ['type' => $type->key, 'language' => $language] + ($source === null ? [] : ['source' => $source->uuid]));
        $this->events->dispatch(self::savedEvent($item));

        return $item;
    }

    /**
     * @param array{title: string, excerpt: string, fields: array<string, mixed>, blocks: list<array<string, mixed>>, note: ?string} $revision
     */
    private function writeRevision(int $itemId, int $number, array $revision): int
    {
        return $this->revisions->insert([
            'uuid' => $this->ids->uuidBytes(),
            'content_item_id' => $itemId,
            'number' => $number,
            'title' => $revision['title'],
            'excerpt' => $revision['excerpt'] === '' ? null : $revision['excerpt'],
            'fields' => Json::encode((object) $revision['fields']),
            'blocks' => Json::encode($revision['blocks']),
            'schema_version' => 1,
            'author_id' => $this->access->currentUserId(),
            'note' => $revision['note'],
            'created_at' => $this->clock->now(),
        ]);
    }

    /**
     * @param list<int>|null $termIds null keeps the current terms
     * @param list<int>|null $roleIds null keeps the current roles
     */
    private function storeAssignments(int $itemId, ?array $termIds, ?array $roleIds): void
    {
        if ($termIds !== null) {
            $this->taxonomies->setTerms($itemId, $termIds);
        }
        if ($roleIds !== null) {
            $this->db->table('content_visibility_roles')->where('content_item_id', $itemId)->delete();
            foreach ($roleIds as $roleId) {
                $this->db->table('content_visibility_roles')->insert(['content_item_id' => $itemId, 'role_id' => $roleId]);
            }
        }
    }

    /**
     * Copies the values of non-translatable fields to the other items of the
     * translation group, as new revisions (ADR-025).
     *
     * @param array<string, mixed> $values
     */
    private function syncSharedFields(ContentItem $item, array $values): void
    {
        $shared = array_filter($this->fieldGroups->fieldsFor($item->typeKey), static fn($f): bool => !$f->translatable);
        if ($shared === []) {
            return;
        }
        foreach ($this->items->translations($item->translationGroup) as $sibling) {
            if ($sibling->id === $item->id || $sibling->isTrashed()) {
                continue;
            }
            $current = $this->currentRevision($sibling);
            if ($current === null) {
                continue;
            }
            $fields = $current->fields;
            foreach ($shared as $field) {
                $fields[$field->key] = $values[$field->key] ?? null;
            }
            if (Json::same($fields, $current->fields)) {
                continue;
            }
            $revisionId = $this->writeRevision($sibling->id, $sibling->revisionCount + 1, [
                'title' => $current->title,
                'excerpt' => $current->excerpt,
                'fields' => $fields,
                'blocks' => array_values(array_map(static fn(array $b): array => array_filter($b, 'is_string', ARRAY_FILTER_USE_KEY), $current->blocks)),
                'note' => 'synced:' . $item->language,
            ]);
            $update = ['current_revision_id' => $revisionId, 'revision_count' => $sibling->revisionCount + 1, 'updated_at' => $this->clock->now()];
            if ($sibling->publishedRevisionId !== null && $sibling->publishedRevisionId === $sibling->currentRevisionId) {
                $update['published_revision_id'] = $revisionId;
            }
            $this->items->update($sibling->id, $update);
            $this->indexer->index($this->items->findById($sibling->id) ?? $sibling);
        }
    }

    /**
     * @param array<string, mixed> $input
     * @param list<array<mixed>> $htmlBaseline blocks whose html blocks may appear in the new tree (HtmlBlockGuard)
     *
     * @return array{0: array<string, mixed>, 1: array{title: string, excerpt: string, fields: array<string, mixed>, blocks: list<array<string, mixed>>, note: ?string}, 2: list<int>|null, 3: list<int>|null, 4: ItemSeo|null}
     *
     * @throws ValidationException
     */
    private function normalize(ContentType $type, string $language, array $input, ?ContentItem $item, ?Revision $current, \DateTimeZone $timezone, array $htmlBaseline = []): array
    {
        $errors = [];
        $has = static fn(string $key): bool => array_key_exists($key, $input);
        $text = static fn(string $key): string => is_string($input[$key] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input[$key])) : (is_int($input[$key] ?? null) ? (string) $input[$key] : '');

        // Revision content.
        $title = $has('title') || $item === null ? $text('title') : ($current->title ?? $item->title);
        if ($title === '') {
            $errors['title'] = 'validation.required';
        } elseif (mb_strlen($title) > 512 || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $title) === 1) {
            $errors['title'] = 'validation.too_long';
        }
        $excerpt = $has('excerpt') || $item === null ? $text('excerpt') : ($current->excerpt ?? '');
        if (!$type->supports('excerpt')) {
            $excerpt = '';
        } elseif (mb_strlen($excerpt) > self::MAX_EXCERPT || preg_match('/[^\P{Cc}\n]/u', $excerpt) === 1) {
            $errors['excerpt'] = 'validation.too_long';
        }

        $definitions = $this->fieldGroups->fieldsFor($type->key);
        $fieldValues = [];
        if ($has('fields') || $item === null) {
            try {
                $fieldValues = $this->fields->normalizeAll($definitions, is_array($input['fields'] ?? null) ? $input['fields'] : [], $language, $timezone);
            } catch (ValidationException $e) {
                foreach ($e->errors as $path => $error) {
                    $errors['fields.' . $path] = $error;
                }
            }
        } else {
            foreach ($definitions as $definition) {
                $fieldValues[$definition->key] = $current?->fields[$definition->key] ?? null;
            }
        }

        $blocks = [];
        if ($type->supports('blocks')) {
            if ($has('blocks') || $item === null) {
                try {
                    $blocks = $this->blocks->normalize($input['blocks'] ?? [], $language, $timezone);
                    $this->htmlGuard->assertAllowed($htmlBaseline, $blocks);
                } catch (ValidationException $e) {
                    foreach ($e->errors as $path => $error) {
                        $errors[$path === '' ? 'blocks' : 'blocks.' . $path] = $error;
                    }
                }
            } else {
                $blocks = array_values(array_map(static fn(array $b): array => array_filter($b, 'is_string', ARRAY_FILTER_USE_KEY), $current->blocks ?? []));
            }
        }
        $note = $text('note');
        $note = $note === '' ? null : mb_substr($note, 0, 255);

        // Item properties.
        $values = [];
        if ($has('slug') || $item === null) {
            $slug = mb_strtolower($text('slug'));
            $auto = $slug === '';
            if ($auto) {
                $slug = Slug::fromText($title) ?: 'item';
            }
            $parentScope = $item->parentId ?? 0;
            if ($has('parent') && $type->supports('parent')) {
                $parentScope = $this->parentFor($type, $language, $text('parent'), $item, $errors) ?? 0;
            }
            if (!Slug::isValid($slug)) {
                $errors['slug'] = 'validation.content.slug';
            } elseif ($this->items->slugTaken($type->id, $language, $parentScope, $slug, $item?->id)) {
                if (!$auto) {
                    $errors['slug'] = 'validation.content.slug_taken';
                } else {
                    $base = $slug;
                    for ($n = 2; $this->items->slugTaken($type->id, $language, $parentScope, $slug, $item?->id); $n++) {
                        $slug = $base . '-' . $n;
                    }
                }
            }
            $values['slug'] = $slug;
        }
        if ($type->supports('parent') && ($has('parent') || $item === null)) {
            $parentId = $this->parentFor($type, $language, $text('parent'), $item, $errors);
            $values['parent_id'] = $parentId;
            $values['parent_scope'] = $parentId ?? 0;
        }
        if ($type->supports('menu_order') && $has('menu_order')) {
            $order = $text('menu_order');
            if ($order === '') {
                $values['menu_order'] = 0;
            } elseif (preg_match('/^-?\d{1,4}$/D', $order) === 1) {
                $values['menu_order'] = (int) $order;
            } else {
                $errors['menu_order'] = 'validation.invalid';
            }
        }
        if ($type->supports('template') && $has('template')) {
            $template = $text('template');
            if ($template !== '' && preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/D', $template) !== 1) {
                $errors['template'] = 'validation.invalid';
            }
            $values['template'] = $template === '' ? null : $template;
        }

        foreach (['publish_at', 'unpublish_at'] as $key) {
            if (!$has($key)) {
                continue;
            }
            $moment = $this->moment($text($key), $timezone);
            if ($moment === false) {
                $errors[$key] = 'validation.content.datetime';

                continue;
            }
            $existing = $key === 'publish_at' ? $item?->publishAt : $item?->unpublishAt;
            if (self::differs($moment, $existing)) {
                if ($item !== null && !$this->access->canPublish($type, $item)) {
                    $errors[$key] = 'validation.content.schedule_permission';

                    continue;
                }
                $values[$key] = $moment;
            }
        }
        $publishAt = array_key_exists('publish_at', $values) ? $values['publish_at'] : $item?->publishAt;
        $unpublishAt = array_key_exists('unpublish_at', $values) ? $values['unpublish_at'] : $item?->unpublishAt;
        if ($publishAt instanceof \DateTimeImmutable && $unpublishAt instanceof \DateTimeImmutable && $unpublishAt <= $publishAt) {
            $errors['unpublish_at'] = 'validation.content.unpublish_order';
        }

        $termIds = null;
        if ($type->supports('taxonomies') && $has('terms')) {
            $termIds = $this->termIds($type, $language, $input['terms'], $errors);
        }

        $roleIds = null;
        if ($has('visibility')) {
            [$visibilityValues, $roleIds] = $this->visibility($type, $item, $input, $text, $errors);
            $values += $visibilityValues;
        }

        $seo = null;
        if ($type->isRoutable && $has('seo')) {
            $seo = $this->seoInput($input['seo'], $language, $timezone, $errors);
        }

        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        return [$values, ['title' => $title, 'excerpt' => $excerpt, 'fields' => $fieldValues, 'blocks' => $blocks, 'note' => $note], $termIds, $roleIds, $seo];
    }

    /**
     * @param array<string, string> $errors
     */
    private function seoInput(mixed $input, string $language, \DateTimeZone $timezone, array &$errors): ItemSeo
    {
        $input = is_array($input) ? $input : [];
        $line = static fn(string $key): string => is_string($input[$key] ?? null) ? trim(preg_replace('/\s+/u', ' ', $input[$key]) ?? '') : '';
        $title = $line('title');
        if (mb_strlen($title) > ItemSeo::MAX_TITLE || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $title) === 1) {
            $errors['seo.title'] = 'validation.too_long';
        }
        $description = $line('description');
        if (mb_strlen($description) > ItemSeo::MAX_DESCRIPTION || preg_match('/[\p{Cc}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', $description) === 1) {
            $errors['seo.description'] = 'validation.too_long';
        }
        $flag = static fn(string $key): bool => in_array($input[$key] ?? null, [true, 1, '1', 'on'], true);
        $image = null;
        try {
            $value = $this->fields->normalizeAll([new FieldDefinition('image', 'media', config: ['kinds' => ['image']])], ['image' => $input['image'] ?? null], $language, $timezone)['image'] ?? null;
            $image = is_string($value) ? $value : null;
        } catch (ValidationException) {
            $errors['seo.image'] = 'validation.media.reference';
        }

        return new ItemSeo($title, $description, $flag('noindex'), $flag('nofollow'), $image);
    }

    /**
     * @param array<string, string> $errors
     */
    private function parentFor(ContentType $type, string $language, string $uuid, ?ContentItem $item, array &$errors): ?int
    {
        if ($uuid === '' || !$type->isHierarchical) {
            return null;
        }
        $parent = $this->items->findByUuid($uuid);
        if ($parent === null || $parent->typeId !== $type->id || $parent->language !== $language || $parent->isTrashed()
            || ($item !== null && $this->items->isSelfOrDescendant($parent->id, $item->id))) {
            $errors['parent'] = 'validation.content.parent';

            return null;
        }

        return $parent->id;
    }

    /**
     * @param array<string, string> $errors
     *
     * @return list<int>
     */
    private function termIds(ContentType $type, string $language, mixed $input, array &$errors): array
    {
        $ids = [];
        $input = is_array($input) ? $input : [];
        foreach ($this->taxonomies->forType($type->key) as $taxonomy) {
            $uuids = $input[$taxonomy->key] ?? [];
            $uuids = array_values(array_filter(is_array($uuids) ? $uuids : [$uuids], static fn(mixed $u): bool => is_string($u) && $u !== ''));
            if (count($uuids) > 100) {
                $errors['terms.' . $taxonomy->key] = 'validation.content.too_many';

                continue;
            }
            /** @var list<string> $uuids */
            $terms = $this->taxonomies->termsByUuid($uuids);
            foreach ($terms as $term) {
                if ($term->taxonomyId !== $taxonomy->id || $term->language !== $language) {
                    $errors['terms.' . $taxonomy->key] = 'validation.content.term';
                }
                $ids[] = $term->id;
            }
            if (count($terms) !== count(array_unique($uuids))) {
                $errors['terms.' . $taxonomy->key] = 'validation.content.term';
            }
        }

        return $ids;
    }

    /**
     * @param array<string, mixed> $input
     * @param \Closure(string): string $text
     * @param array<string, string> $errors
     *
     * @return array{0: array<string, mixed>, 1: list<int>|null}
     */
    private function visibility(ContentType $type, ?ContentItem $item, array $input, \Closure $text, array &$errors): array
    {
        $visibility = $text('visibility');
        if (!in_array($visibility, self::VISIBILITIES, true)) {
            $errors['visibility'] = 'validation.invalid';

            return [[], null];
        }
        $roleIds = [];
        if ($visibility === 'roles') {
            $slugs = is_array($input['visibility_roles'] ?? null) ? array_values(array_filter($input['visibility_roles'], 'is_string')) : [];
            if ($slugs !== []) {
                $rows = $this->db->table('roles')->select('id', 'slug')->whereIn('slug', $slugs)->get();
                $roleIds = array_map(static fn(array $row): int => Row::int($row, 'id'), $rows);
            }
            if ($roleIds === [] || count($roleIds) !== count(array_unique($slugs))) {
                $errors['visibility_roles'] = 'validation.content.visibility_roles';
            }
        }
        $values = ['visibility' => $visibility];
        if ($visibility === 'password') {
            $password = is_string($input['password'] ?? null) ? $input['password'] : '';
            if ($password !== '') {
                if (mb_strlen($password) < 4 || strlen($password) > 200) {
                    $errors['password'] = 'validation.content.visibility_password';
                }
                $values['password_hash'] = $this->hasher->hash($password);
            } elseif ($item === null || $item->visibility !== 'password') {
                $errors['password'] = 'validation.content.visibility_password';
            }
        } else {
            $values['password_hash'] = null;
        }
        if ($item !== null && $visibility !== $item->visibility && !$this->access->canPublish($type, $item)) {
            $errors['visibility'] = 'validation.content.visibility_permission';
        }

        return [$values, $roleIds];
    }

    private function moment(string $value, \DateTimeZone $timezone): \DateTimeImmutable|false|null
    {
        if ($value === '') {
            return null;
        }
        foreach (['!Y-m-d\TH:i', '!Y-m-d\TH:i:s'] as $format) {
            $moment = \DateTimeImmutable::createFromFormat($format, $value, $timezone);
            if ($moment !== false && $moment->format(substr($format, 1)) === $value) {
                return $moment->setTimezone(new \DateTimeZone('UTC'));
            }
        }

        return false;
    }

    private static function differs(?\DateTimeImmutable $a, ?\DateTimeImmutable $b): bool
    {
        if ($a === null || $b === null) {
            return $a !== $b;
        }

        return $a->format('Y-m-d H:i') !== $b->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i');
    }

    private function timezone(): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->site->timezone);
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    private static function savedEvent(ContentItem $item): DomainEvent
    {
        return new DomainEvent('content.item.saved', [
            'uuid' => $item->uuid,
            'type' => $item->typeKey,
            'language' => $item->language,
            'status' => $item->status,
            'revision' => $item->revisionCount,
        ]);
    }
}
