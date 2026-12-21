<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Content\EditorOperation;
use Cms\Admin\Content\EditorView;
use Cms\Admin\Content\FormValues;
use Cms\Admin\Content\PatternInsertion;
use Cms\Admin\Http\AdminPage;
use Cms\Content\Block\BlockRenderer;
use Cms\Content\ContentAccess;
use Cms\Content\ContentService;
use Cms\Content\Field\FieldGroupRepository;
use Cms\Content\Item\ContentItem;
use Cms\Content\Item\ContentItemRepository;
use Cms\Content\Item\ContentListQuery;
use Cms\Content\Item\ContentReader;
use Cms\Content\Item\ContentStatus;
use Cms\Content\Item\RevisionRepository;
use Cms\Content\Item\TrashService;
use Cms\Content\Seo\ItemSeoRepository;
use Cms\Content\Taxonomy\TaxonomyRepository;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\Transition;
use Cms\Content\Workflow\WorkflowService;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Database\Connection;
use Cms\Database\Row;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaRepository;
use Cms\Theme\ThemeManifest;
use Cms\Theme\ThemeRegistry;
use Cms\View\PageRenderer;
use Psr\Clock\ClockInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Content list and editor (ADR-025). The editor is a server-rendered form:
 * block and repeater buttons re-render it without saving, so it works with
 * no JavaScript; content-editor.js only restores focus and warns about
 * unsaved changes.
 */
final readonly class ContentController
{
    private const int PARENT_CANDIDATES = 200;
    private const int TERM_LIMIT = 300;

    public function __construct(
        private AdminPage $page,
        private ContentTypeRepository $types,
        private ContentItemRepository $items,
        private RevisionRepository $revisions,
        private ContentService $content,
        private WorkflowService $workflow,
        private TrashService $trash,
        private ContentAccess $access,
        private ContentReader $reader,
        private FieldGroupRepository $fieldGroups,
        private TaxonomyRepository $taxonomies,
        private LanguageRepository $languages,
        private EditorView $editor,
        private EditorOperation $operations,
        private PatternInsertion $patterns,
        private FormValues $formValues,
        private BlockRenderer $renderer,
        private TranslatorInterface $translator,
        private PageRenderer $pages,
        private ThemeRegistry $themes,
        private Connection $db,
        private ClockInterface $clock,
        private ItemSeoRepository $seo,
        private MediaRepository $media,
        private \Cms\Content\OwnershipService $ownership,
    ) {}

    public function overview(ServerRequestInterface $request): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $counts = [];
        $table = $this->db->quoteTable('content_items');
        foreach ($this->db->select("SELECT `content_type_id`, COUNT(*) AS n FROM {$table} WHERE `status` <> 'trash' GROUP BY `content_type_id`") as $row) {
            $counts[Row::int($row, 'content_type_id')] = Row::int($row, 'n');
        }
        $rows = [];
        foreach ($this->types->all() as $type) {
            $rows[] = ['type' => $type, 'name' => $type->plural($locale), 'count' => $counts[$type->id] ?? 0, 'can_create' => $this->access->canCreate($type)];
        }

        return $this->page->render($request, 'admin/content/overview.html.twig', ['page_title' => 'content.title', 'rows' => $rows]);
    }

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $locale = $this->page->locale($request);
        $language = $this->page->query($request, 'language');
        $language = $this->languages->find($language) !== null ? $language : '';
        $status = $this->page->query($request, 'status');
        $trash = $status === ContentStatus::TRASH;
        $status = in_array($status, ContentStatus::ALL, true) ? $status : '';
        $sort = $this->page->query($request, 'sort');
        $sort = in_array($sort, ContentListQuery::SORTS, true) ? $sort : 'updated';
        $search = $this->page->query($request, 'q');
        $query = ['language' => $language, 'status' => $status, 'sort' => $sort === 'updated' ? '' : $sort, 'q' => $search];

        $counts = $this->items->countByStatus($type->id, $language === '' ? null : $language);
        $total = $trash ? $counts[ContentStatus::TRASH] : ($status === '' ? array_sum($counts) - $counts[ContentStatus::TRASH] : $counts[$status]);
        if ($search !== '') {
            $total = $this->items->list(new ContentListQuery($type->id, $language === '' ? null : $language, $status === '' || $trash ? null : $status, $trash, $search, limit: 1))['total'];
        }
        $pagination = $this->page->pagination($request, $total, $query);
        $result = $this->items->list(new ContentListQuery(
            $type->id,
            $language === '' ? null : $language,
            $status === '' || $trash ? null : $status,
            $trash,
            $search,
            null,
            $sort,
            $pagination['limit'],
            $pagination['offset'],
        ));
        $rows = [];
        foreach ($result['items'] as $item) {
            $rows[] = [
                'item' => $item,
                'can_edit' => $this->access->canEdit($type, $item),
                'can_delete' => $this->access->canDelete($type, $item),
                'can_purge' => $this->access->canPurge($type, $item),
            ];
        }

        return $this->page->render($request, 'admin/content/index.html.twig', [
            'type' => $type,
            'type_name' => $type->plural($locale),
            'heading' => $type->plural($locale),
            'rows' => $rows,
            'counts' => $counts,
            'filters' => ['language' => $language, 'status' => $trash ? ContentStatus::TRASH : $status, 'sort' => $sort, 'q' => $search],
            'languages' => $this->languages->all(),
            'statuses' => array_values(array_diff(ContentStatus::ALL, [ContentStatus::TRASH])),
            'pagination' => $pagination,
            'can_create' => $this->access->canCreate($type),
            'trash' => $trash,
            'breadcrumbs' => [['label' => $this->t($request, 'content.title'), 'path' => '/admin/content'], ['label' => $type->plural($locale), 'path' => '']],
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $this->access->assertCreate($type);
        $language = $this->page->query($request, 'language');
        if ($this->languages->find($language) === null) {
            $language = $this->languages->default()->code ?? 'en';
        }

        return $this->editorPage($request, $type, null, $language, [
            'title' => '', 'slug' => '', 'excerpt' => '', 'parent' => '', 'menu_order' => '0', 'template' => '',
            'publish_at' => '', 'unpublish_at' => '', 'visibility' => 'public', 'visibility_roles' => [], 'note' => '',
            'fields' => $this->formValues->fields($this->fieldGroups->fieldsFor($type->key), [], $this->timezone($request)),
            'blocks' => [], 'terms' => [],
            'seo' => self::seoValues(null),
        ]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->type($request);
        $this->access->assertCreate($type);
        $values = $this->posted($request);
        $language = $this->page->input($request, 'language');
        if ($this->languages->find($language) === null) {
            throw new NotFoundHttpException();
        }
        $op = $this->page->input($request, 'op');
        if (EditorOperation::isEditorOp($op)) {
            return $this->applyOperation($request, $type, null, $language, $values, $op);
        }
        try {
            $item = $this->content->create($type->key, $language, $this->serviceInput($values), $this->timezone($request));
        } catch (ValidationException $e) {
            return $this->editorPage($request, $type, null, $language, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'content.created', ['title' => $item->title]);
        $this->transitionAfterSave($request, $item, $op);

        return $this->page->redirect($request, $this->path($item));
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        if (!$this->access->canEdit($type, $item) || $item->isTrashed()) {
            return $this->page->redirect($request, $this->path($item) . '/preview');
        }

        return $this->editorPage($request, $type, $item, $item->language, $this->stored($request, $type, $item));
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $this->access->assertEdit($type, $item);
        $values = $this->posted($request);
        $op = $this->page->input($request, 'op');
        if (EditorOperation::isEditorOp($op)) {
            return $this->applyOperation($request, $type, $item, $item->language, $values, $op);
        }
        try {
            $item = $this->content->save($item->uuid, $this->serviceInput($values) + ['revision' => $this->page->input($request, 'revision')], $this->timezone($request));
        } catch (ValidationException $e) {
            return $this->editorPage($request, $type, $item, $item->language, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'content.saved', ['title' => $item->title]);
        $this->transitionAfterSave($request, $item, $op);

        return $this->page->redirect($request, $this->path($item));
    }

    public function transition(ServerRequestInterface $request): ResponseInterface
    {
        [, $item] = $this->item($request);
        $this->applyTransition($request, $item, $this->page->input($request, 'transition'), $this->page->input($request, 'comment'));

        return $this->page->redirect($request, $this->path($item));
    }

    public function trash(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $this->trash->trash($item->uuid);
        $this->page->flash($request, 'success', 'content.trashed', ['title' => $item->title]);

        return $this->page->redirect($request, '/admin/content/' . $type->key);
    }

    public function restore(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $this->trash->restore($item->uuid);
        $this->page->flash($request, 'success', 'content.restored', ['title' => $item->title]);

        return $this->page->redirect($request, '/admin/content/' . $type->key . '?status=trash');
    }

    public function purge(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $back = '/admin/content/' . $type->key . '?status=trash';
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        try {
            $this->trash->purge($item->uuid);
            $this->page->flash($request, 'success', 'content.purged', ['title' => $item->title]);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }
        }

        return $this->page->redirect($request, $back);
    }

    public function translate(ServerRequestInterface $request): ResponseInterface
    {
        [, $item] = $this->item($request);
        try {
            $translation = $this->content->translate($item->uuid, $this->page->input($request, 'language'));
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, $this->path($item));
        }
        $this->page->flash($request, 'success', 'content.translation_created', ['language' => $translation->language]);

        return $this->page->redirect($request, $this->path($translation));
    }

    public function revisions(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $pagination = $this->page->pagination($request, $item->revisionCount);

        return $this->page->render($request, 'admin/content/revisions.html.twig', [
            'heading' => $this->t($request, 'content.revisions.title', ['title' => $item->title]),
            'item' => $item,
            'type' => $type,
            'revisions' => $this->revisions->forItem($item->id, $pagination['limit'], $pagination['offset']),
            'pagination' => $pagination,
            'can_edit' => $this->access->canEdit($type, $item) && !$item->isTrashed(),
            'breadcrumbs' => $this->crumbs($request, $type, $item, $this->t($request, 'content.revisions.short')),
        ]);
    }

    public function restoreRevision(ServerRequestInterface $request): ResponseInterface
    {
        [, $item] = $this->item($request);
        try {
            $this->content->restoreRevision($item->uuid, $this->page->parameter($request, 'revision'));
            $this->page->flash($request, 'success', 'content.revisions.restored');
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }
        }

        return $this->page->redirect($request, $this->path($item));
    }

    public function preview(ServerRequestInterface $request): ResponseInterface
    {
        [$type, $item] = $this->item($request);
        $revision = $this->content->currentRevision($item);
        $language = $this->languages->find($item->language);

        return $this->page->render($request, 'admin/content/preview.html.twig', [
            'heading' => $this->t($request, 'content.preview.title', ['title' => $item->title]),
            'item' => $item,
            'type' => $type,
            'revision' => $revision,
            'language' => $language,
            'body' => $revision === null ? '' : $this->renderer->render($revision->blocks, $item->language, true),
            'can_edit' => $this->access->canEdit($type, $item) && !$item->isTrashed(),
            'breadcrumbs' => $this->crumbs($request, $type, $item, $this->t($request, 'content.preview.short')),
        ]);
    }

    private function transitionAfterSave(ServerRequestInterface $request, ContentItem $item, string $op): void
    {
        if (str_starts_with($op, 'save-transition:')) {
            $this->applyTransition($request, $item, substr($op, strlen('save-transition:')), '');
        }
    }

    private function applyTransition(ServerRequestInterface $request, ContentItem $item, string $key, string $comment): void
    {
        try {
            $result = $this->workflow->step($item->uuid, $key, $comment);
            $updated = $result->item;
            if ($result->held !== null) {
                $this->page->flash($request, 'success', 'content.transition.held', ['title' => $updated->title, 'step' => $this->t($request, $result->held->messageKey, $result->held->parameters)]);
            } else {
                $this->page->flash($request, 'success', 'content.transition.done.' . ($updated->status === ContentStatus::SCHEDULED ? 'scheduled' : $updated->status), ['title' => $updated->title]);
            }
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }
        } catch (AuthorizationException) {
            $this->page->flash($request, 'danger', 'content.transition.denied');
        }
    }

    /**
     * @param array<string, mixed> $values
     */
    private function applyOperation(ServerRequestInterface $request, ContentType $type, ?ContentItem $item, string $language, array $values, string $op): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (PatternInsertion::isPatternOp($op)) {
            $addPatterns = is_array($body) && is_array($body['add_pattern'] ?? null) ? $body['add_pattern'] : [];
            $result = $this->patterns->apply($op, is_array($values['blocks'] ?? null) ? $values['blocks'] : [], $addPatterns, $language, $this->timezone($request));
            $values['blocks'] = $result['blocks'];

            return $this->editorPage($request, $type, $item, $language, $values, [], $result['refused'] ? 422 : 200, $result['focus'], true, $result['refused'] ? 'content.pattern.refused' : null);
        }
        $addTypes = is_array($body) && is_array($body['add_type'] ?? null) ? $body['add_type'] : [];
        $result = $this->operations->apply(
            $op,
            is_array($values['blocks'] ?? null) ? $values['blocks'] : [],
            is_array($values['fields'] ?? null) ? $values['fields'] : [],
            $addTypes,
        );
        $values['blocks'] = $result['blocks'];
        $values['fields'] = $result['fields'];

        return $this->editorPage($request, $type, $item, $language, $values, [], 200, $result['focus'], true);
    }

    /**
     * @param array<string, mixed> $values form-shaped values
     * @param array<string, string> $errors
     */
    private function editorPage(ServerRequestInterface $request, ContentType $type, ?ContentItem $item, string $language, array $values, array $errors = [], int $status = 200, string $focus = '', bool $unsaved = false, ?string $notice = null): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $fields = $this->fieldGroups->fieldsFor($type->key);
        $fieldWidgets = [];
        $groups = [];
        foreach ($this->fieldGroups->forType($type->key) as $group) {
            $widgets = $this->editor->fields($group->fields, is_array($values['fields'] ?? null) ? $values['fields'] : [], $errors, $locale);
            $groups[] = ['name' => $group->name($locale), 'position' => $group->position, 'widgets' => $widgets, 'key' => $group->key];
            array_push($fieldWidgets, ...$widgets);
        }
        unset($fields);
        $blocks = $type->supports('blocks') ? $this->editor->blocks(is_array($values['blocks'] ?? null) ? $values['blocks'] : [], $errors, $locale, $language) : ['blocks' => [], 'add_types' => [], 'add_patterns' => []];

        $taxonomies = [];
        if ($type->supports('taxonomies')) {
            foreach ($this->taxonomies->forType($type->key) as $taxonomy) {
                $terms = array_slice($this->taxonomies->terms($taxonomy->id, $language), 0, self::TERM_LIMIT);
                $termValues = is_array($values['terms'] ?? null) ? $values['terms'] : [];
                $checked = is_array($termValues[$taxonomy->key] ?? null) ? $termValues[$taxonomy->key] : [];
                $taxonomies[] = ['taxonomy' => $taxonomy, 'name' => $taxonomy->name($locale), 'terms' => $terms, 'checked' => $checked];
            }
        }
        $parents = [];
        if ($type->supports('parent') && $type->isHierarchical) {
            foreach ($this->items->candidates([$type->id], $language, $item?->id, self::PARENT_CANDIDATES, is_string($values['parent'] ?? null) && $values['parent'] !== '' ? [$values['parent']] : []) as $candidate) {
                $parents[] = ['value' => $candidate->uuid, 'label' => $candidate->title];
            }
        }
        $roles = [];
        foreach ($this->db->table('roles')->select('slug', 'name')->orderBy('id')->get() as $row) {
            $names = json_decode(Row::string($row, 'name'), true);
            $roles[] = ['value' => Row::string($row, 'slug'), 'label' => is_array($names) && is_string($names[$locale] ?? $names['en'] ?? null) ? ($names[$locale] ?? $names['en']) : Row::string($row, 'slug')];
        }

        $transitions = [];
        $review = [];
        $history = [];
        $translations = [];
        if ($item !== null) {
            foreach ($this->workflow->available($item) as $transition) {
                if ($transition->commentRequired) {
                    $review[] = $transition;
                } else {
                    $transitions[] = $transition;
                }
            }
            if ($review !== []) {
                $review = [...$review, ...array_filter($transitions, static fn(Transition $t): bool => $t->key === 'approve')];
            }
            $history = $this->workflow->history($item, 20);
            $existing = [];
            foreach ($this->reader->switcher($item) as $entry) {
                $existing[$entry['language']] = $entry;
            }
            foreach ($this->languages->all() as $code => $lang) {
                if ($code === $item->language) {
                    continue;
                }
                if (isset($existing[$code]) || $lang->isEnabled) {
                    $translations[] = ['language' => $lang, 'entry' => $existing[$code] ?? null];
                }
            }
        }
        $summaryWidgets = [...$fieldWidgets, ...$blocks['blocks']];
        foreach (['title', 'description', 'image'] as $key) {
            $summaryWidgets[] = ['error_key' => 'seo.' . $key, 'label' => $this->t($request, 'content.seo.' . $key)];
        }
        $seo = is_array($values['seo'] ?? null) ? $values['seo'] : self::seoValues(null);
        $seoImage = [];
        if (is_string($seo['image'] ?? null) && $seo['image'] !== '') {
            foreach ($this->media->findMany([$seo['image']]) as $media) {
                $seoImage[] = ['title' => $media->title($locale, $media->originalName)];
            }
        }
        $languageModel = $this->languages->find($language);
        $heading = $item === null
            ? $this->t($request, 'content.new', ['type' => $type->name($locale)])
            : $this->t($request, 'content.edit', ['title' => $item->title]);

        return $this->page->render($request, 'admin/content/editor.html.twig', [
            'heading' => $heading,
            'type' => $type,
            'type_name' => $type->name($locale),
            'item' => $item,
            'language' => $languageModel,
            'values' => $values,
            'errors' => $errors,
            'summary' => $this->editor->summary($errors, $summaryWidgets, $locale),
            'field_groups' => $groups,
            'blocks' => $blocks,
            'taxonomies' => $taxonomies,
            'parents' => $parents,
            'template_options' => $type->supports('template') ? $this->templateOptions($request, $type, is_string($values['template'] ?? null) ? $values['template'] : '') : [],
            'roles' => $roles,
            'transitions' => $transitions,
            'review' => $review,
            'history' => $history,
            'translations' => $translations,
            'focus' => $focus,
            'unsaved' => $unsaved,
            'notice' => $notice,
            'can_publish' => $item === null ? $this->access->canCreate($type) : $this->access->canPublish($type, $item),
            'can_delete' => $item !== null && $this->access->canDelete($type, $item),
            'owner_options' => $item !== null && !$item->isTrashed() && $this->access->canTransfer() && $this->access->canEdit($type, $item) ? $this->ownerOptions($item) : null,
            'can_translate' => $item !== null && $this->access->canCreate($type),
            'base_revision' => $item === null ? 0 : (int) ($this->page->input($request, 'revision') !== '' ? $this->page->input($request, 'revision') : $item->revisionCount),
            'live' => $item !== null && $item->isLive($this->clock->now()),
            'breadcrumbs' => $this->crumbs($request, $type, $item, $item === null ? $heading : null),
            'seo' => $seo,
            'seo_image' => $seoImage,
        ], $status);
    }

    /**
     * Form-shaped values of the item's working revision.
     *
     * @return array<string, mixed>
     */
    private function stored(ServerRequestInterface $request, ContentType $type, ContentItem $item): array
    {
        $timezone = $this->timezone($request);
        $revision = $this->content->currentRevision($item);
        $local = static fn(?\DateTimeImmutable $d): string => $d === null ? '' : $d->setTimezone($timezone)->format('Y-m-d\TH:i');

        return [
            'title' => $revision->title ?? $item->title,
            'slug' => $item->slug,
            'excerpt' => $revision->excerpt ?? '',
            'parent' => $item->parentUuid ?? '',
            'menu_order' => (string) $item->menuOrder,
            'template' => $item->template ?? '',
            'publish_at' => $local($item->publishAt),
            'unpublish_at' => $local($item->unpublishAt),
            'visibility' => $item->visibility,
            'visibility_roles' => $this->reader->visibilityRoles($item),
            'note' => '',
            'fields' => $this->formValues->fields($this->fieldGroups->fieldsFor($type->key), $revision->fields ?? [], $timezone),
            'blocks' => $this->formValues->blocks($revision->blocks ?? [], $timezone),
            'terms' => $this->taxonomies->termUuidsFor($item->id),
            'seo' => self::seoValues($this->seo->find($item->id)->toArray()),
        ];
    }

    /**
     * Form values of the "Search engines" panel.
     *
     * @param array<mixed>|null $stored
     *
     * @return array{title: string, description: string, image: string, noindex: bool, nofollow: bool}
     */
    private static function seoValues(?array $stored): array
    {
        $string = static fn(string $key): string => is_string($stored[$key] ?? null) ? $stored[$key] : '';

        return [
            'title' => $string('title'),
            'description' => $string('description'),
            'image' => $string('image'),
            'noindex' => in_array($stored['noindex'] ?? null, [true, '1', 'on'], true),
            'nofollow' => in_array($stored['nofollow'] ?? null, [true, '1', 'on'], true),
        ];
    }

    /**
     * The submitted editor form.
     *
     * @return array<string, mixed>
     */
    private function posted(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        $body = is_array($body) ? $body : [];
        $values = [];
        foreach (['title', 'slug', 'excerpt', 'parent', 'menu_order', 'template', 'publish_at', 'unpublish_at', 'visibility', 'password', 'note'] as $key) {
            $values[$key] = is_string($body[$key] ?? null) ? $body[$key] : '';
        }
        $values['visibility_roles'] = $this->page->inputList($request, 'visibility_roles');
        $values['fields'] = is_array($body['fields'] ?? null) ? $body['fields'] : [];
        $values['blocks'] = is_array($body['blocks'] ?? null) ? $body['blocks'] : [];
        $values['terms'] = is_array($body['terms'] ?? null) ? $body['terms'] : [];
        $values['seo'] = self::seoValues(is_array($body['seo'] ?? null) ? $body['seo'] : null);

        return $values;
    }

    /**
     * @param array<string, mixed> $values
     *
     * @return array<string, mixed>
     */
    private function serviceInput(array $values): array
    {
        $input = $values;
        if (($input['visibility'] ?? '') === '') {
            unset($input['visibility'], $input['password'], $input['visibility_roles']);
        }

        return $input;
    }

    /**
     * @return array{0: ContentType, 1: ContentItem}
     */
    private function item(ServerRequestInterface $request): array
    {
        $type = $this->type($request);
        try {
            $item = $this->content->require($this->page->parameter($request, 'uuid'));
        } catch (ValidationException) {
            throw new NotFoundHttpException();
        }
        if ($item->typeId !== $type->id) {
            throw new NotFoundHttpException();
        }

        return [$type, $item];
    }

    private function type(ServerRequestInterface $request): ContentType
    {
        $this->access->assertView();

        return $this->types->find($this->page->parameter($request, 'type')) ?? throw new NotFoundHttpException();
    }

    private function path(ContentItem $item): string
    {
        return '/admin/content/' . $item->typeKey . '/' . $item->uuid;
    }

    /**
     * The active theme's templates for the type, plus the stored choice when
     * the theme no longer offers it (ADR-027). Empty without a theme.
     *
     * @return list<array{value: string, label: string}>
     */
    private function templateOptions(ServerRequestInterface $request, ContentType $type, string $current): array
    {
        $chain = $this->themes->active();
        if ($chain === null) {
            return [];
        }
        $locale = $this->page->locale($request);
        $options = [['value' => '', 'label' => $this->t($request, 'content.field.template.default')]];
        $templates = $chain->templatesFor($type->key);
        foreach ($templates as $key => $labels) {
            $options[] = ['value' => $key, 'label' => ThemeManifest::label($labels, $locale, $key)];
        }
        if ($current !== '' && !array_key_exists($current, $templates)) {
            $options[] = ['value' => $current, 'label' => $this->t($request, 'content.field.template.unavailable', ['template' => $current])];
        }

        return $options;
    }

    private function timezone(ServerRequestInterface $request): \DateTimeZone
    {
        try {
            return new \DateTimeZone($this->pages->timezone($request));
        } catch (\Exception) {
            return new \DateTimeZone('UTC');
        }
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function ownerOptions(ContentItem $item): array
    {
        $options = [];
        foreach ($this->ownership->candidates() as $user) {
            if ($user->id !== $item->ownerId) {
                $options[] = ['value' => $user->uuid, 'label' => $user->displayName];
            }
        }

        return $options;
    }

    /**
     * @param array<string, string|int|float> $parameters
     */
    private function t(ServerRequestInterface $request, string $key, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $this->page->locale($request));
    }

    /**
     * @return list<array{label: string, path: string}>
     */
    private function crumbs(ServerRequestInterface $request, ContentType $type, ?ContentItem $item, ?string $last): array
    {
        $locale = $this->page->locale($request);
        $crumbs = [
            ['label' => $this->t($request, 'content.title'), 'path' => '/admin/content'],
            ['label' => $type->plural($locale), 'path' => '/admin/content/' . $type->key],
        ];
        if ($item !== null) {
            $crumbs[] = ['label' => $item->title, 'path' => $last === null ? '' : $this->path($item)];
        }
        if ($last !== null) {
            $crumbs[] = ['label' => $last, 'path' => ''];
        }

        return $crumbs;
    }
}
