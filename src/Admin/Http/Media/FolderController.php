<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Media;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\Media\FolderService;
use Cms\Media\MediaFolder;
use Cms\Media\MediaRepository;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Media folders (`media.edit_any`, ADR-026).
 */
final readonly class FolderController
{
    public function __construct(
        private AdminPage $page,
        private FolderService $folders,
        private MediaRepository $media,
        private TranslatorInterface $translator,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        return $this->listPage($request, ['name' => '', 'parent' => '']);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = $this->values($request);
        try {
            $folder = $this->folders->create($values);
        } catch (ValidationException $e) {
            return $this->listPage($request, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'media.folders.created', ['name' => $folder->name]);

        return $this->page->redirect($request, '/admin/media/folders');
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->folder($request);
        $parent = $folder->parentId === null ? null : $this->media->findFolderById($folder->parentId);

        return $this->form($request, $folder, ['name' => $folder->name, 'parent' => $parent->uuid ?? '']);
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->folder($request);
        $values = $this->values($request);
        try {
            $folder = $this->folders->update($folder->uuid, $values);
        } catch (ValidationException $e) {
            return $this->form($request, $folder, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'media.folders.saved', ['name' => $folder->name]);

        return $this->page->redirect($request, '/admin/media/folders');
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $folder = $this->folder($request);
        try {
            $this->folders->delete($folder->uuid);
            $this->page->flash($request, 'success', 'media.folders.deleted', ['name' => $folder->name]);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, '/admin/media/folders/' . $folder->uuid);
        }

        return $this->page->redirect($request, '/admin/media/folders');
    }

    /**
     * @return array{name: string, parent: string}
     */
    private function values(ServerRequestInterface $request): array
    {
        return ['name' => $this->page->input($request, 'name'), 'parent' => $this->page->input($request, 'parent')];
    }

    /**
     * @param array{name: string, parent: string} $values
     * @param array<string, string> $errors
     */
    private function listPage(ServerRequestInterface $request, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $folders = $this->media->folders();

        return $this->page->render($request, 'admin/media/folders.html.twig', [
            'page_title' => 'media.folders.title',
            'folders' => $folders,
            'parents' => $this->parentOptions($request, $folders, null),
            'values' => $values,
            'errors' => $errors,
            'breadcrumbs' => [
                ['label' => $this->t($request, 'media.title'), 'path' => '/admin/media'],
                ['label' => $this->t($request, 'media.folders.title'), 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @param array{name: string, parent: string} $values
     * @param array<string, string> $errors
     */
    private function form(ServerRequestInterface $request, MediaFolder $folder, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        return $this->page->render($request, 'admin/media/folder_form.html.twig', [
            'heading' => $this->t($request, 'media.folders.edit', ['name' => $folder->name]),
            'folder' => $folder,
            'parents' => $this->parentOptions($request, $this->media->folders(), $folder),
            'values' => $values,
            'errors' => $errors,
            'breadcrumbs' => [
                ['label' => $this->t($request, 'media.title'), 'path' => '/admin/media'],
                ['label' => $this->t($request, 'media.folders.title'), 'path' => '/admin/media/folders'],
                ['label' => $folder->name, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * Folders that may be the parent: never the folder itself or its descendants.
     *
     * @param list<MediaFolder> $folders tree-ordered
     *
     * @return list<array{value: string, label: string}>
     */
    private function parentOptions(ServerRequestInterface $request, array $folders, ?MediaFolder $self): array
    {
        $options = [['value' => '', 'label' => $this->t($request, 'media.folders.top')]];
        $skipDepth = null;
        foreach ($folders as $folder) {
            if ($skipDepth !== null && $folder->depth > $skipDepth) {
                continue;
            }
            $skipDepth = null;
            if ($self !== null && $folder->id === $self->id) {
                $skipDepth = $folder->depth;

                continue;
            }
            $options[] = ['value' => $folder->uuid, 'label' => str_repeat('— ', $folder->depth) . $folder->name];
        }

        return $options;
    }

    private function folder(ServerRequestInterface $request): MediaFolder
    {
        return $this->media->findFolder($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function t(ServerRequestInterface $request, string $key, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $this->page->locale($request));
    }
}
