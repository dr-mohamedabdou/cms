<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Content;

use Cms\Admin\Http\AdminPage;
use Cms\Content\Json;
use Cms\Content\Schema\ContentTypeService;
use Cms\Content\Type\ContentType;
use Cms\Content\Type\ContentTypeRepository;
use Cms\Content\Workflow\WorkflowRepository;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Content type definitions (`content_types.manage`, ADR-025).
 */
final readonly class ContentTypeController
{
    public function __construct(
        private AdminPage $page,
        private ContentTypeRepository $types,
        private ContentTypeService $service,
        private WorkflowRepository $workflows,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->page->render($request, 'admin/schema/types.html.twig', [
            'page_title' => 'schema.title',
            'tab' => 'types',
            'types' => $this->types->all(),
            'locale' => $this->page->locale($request),
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->form($request, null, [
            'key' => '', 'name' => [], 'name_plural' => [], 'url_base' => [], 'hierarchical' => false, 'routable' => true,
            'has_archive' => false, 'supports' => ['title', 'excerpt', 'blocks', 'revisions'], 'workflow' => 'editorial',
        ]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = $this->values($request);
        try {
            $type = $this->service->create($values);
        } catch (ValidationException $e) {
            return $this->form($request, null, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.type.created', ['name' => $type->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/types/' . $type->key);
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->target($request);
        $workflow = null;
        foreach ($this->workflows->all() as $candidate) {
            if ($candidate->id === $type->workflowId) {
                $workflow = $candidate->key;
            }
        }

        return $this->form($request, $type, [
            'key' => $type->key, 'name' => $type->name, 'name_plural' => $type->namePlural, 'url_base' => $type->urlBase,
            'hierarchical' => $type->isHierarchical, 'routable' => $type->isRoutable, 'has_archive' => $type->hasArchive,
            'supports' => $type->supports, 'workflow' => $workflow ?? '',
        ]);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->target($request);
        $values = ['key' => $type->key] + $this->values($request);
        try {
            $this->service->update($type->key, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $type, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'schema.type.saved', ['name' => $type->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/types/' . $type->key);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $type = $this->target($request);
        $back = '/admin/schema/types/' . $type->key;
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        try {
            $this->service->delete($type->key);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, $back);
        }
        $this->page->flash($request, 'success', 'schema.type.deleted', ['name' => $type->name($this->page->locale($request))]);

        return $this->page->redirect($request, '/admin/schema/types');
    }

    /**
     * @return array<string, mixed>
     */
    private function values(ServerRequestInterface $request): array
    {
        return [
            'key' => strtolower(trim($this->page->input($request, 'key'))),
            'name' => $this->page->inputMap($request, 'name'),
            'name_plural' => $this->page->inputMap($request, 'name_plural'),
            'url_base' => $this->page->inputMap($request, 'url_base'),
            'hierarchical' => $this->page->input($request, 'hierarchical') === '1',
            'routable' => $this->page->input($request, 'routable') === '1',
            'has_archive' => $this->page->input($request, 'has_archive') === '1',
            'supports' => $this->page->inputList($request, 'supports'),
            'workflow' => $this->page->input($request, 'workflow'),
        ];
    }

    private function target(ServerRequestInterface $request): ContentType
    {
        return $this->types->find($this->page->parameter($request, 'key')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, mixed> $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, ?ContentType $type, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $features = [];
        foreach (ContentType::FEATURES as $feature) {
            $features[] = ['value' => $feature, 'label' => $this->translator->translate('schema.feature.' . $feature, [], $locale), 'disabled' => $feature === 'title'];
        }
        $workflows = [];
        foreach ($this->workflows->all() as $workflow) {
            $workflows[] = ['value' => $workflow->key, 'label' => Json::pick($workflow->name, $locale, $workflow->key)];
        }
        $heading = $type === null
            ? $this->translator->translate('schema.type.new', [], $locale)
            : $this->translator->translate('schema.type.edit', ['name' => $type->name($locale)], $locale);

        return $this->page->render($request, 'admin/schema/type_form.html.twig', [
            'heading' => $heading,
            'tab' => 'types',
            'type' => $type,
            'values' => $values,
            'errors' => $errors,
            'features' => $features,
            'workflows' => $workflows,
            'text_languages' => $this->translator->available(),
            'breadcrumbs' => [
                ['label' => $this->translator->translate('schema.title', [], $locale), 'path' => '/admin/schema/types'],
                ['label' => $heading, 'path' => ''],
            ],
        ], $status);
    }
}
