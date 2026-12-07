<?php

declare(strict_types=1);

namespace Cms\Admin\Http\Media;

use Cms\Admin\Http\AdminPage;
use Cms\Contracts\Auth\AuthorizationException;
use Cms\Contracts\I18n\TranslatorInterface;
use Cms\Contracts\Site\SiteContext;
use Cms\Contracts\Validation\ValidationException;
use Cms\Http\Exception\NotFoundHttpException;
use Cms\I18n\LanguageRepository;
use Cms\Media\MediaAccess;
use Cms\Media\MediaConfig;
use Cms\Media\MediaFolder;
use Cms\Media\MediaItem;
use Cms\Media\MediaPermissions;
use Cms\Media\MediaPresenter;
use Cms\Media\MediaQuery;
use Cms\Media\MediaRepository;
use Cms\Media\MediaService;
use Cms\Media\MediaStorage;
use Cms\Media\Upload\FileType;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;
use Psr\Http\Message\UploadedFileInterface;

/**
 * The media library (ADR-026): list, upload, edit, delete, the picker used
 * by media fields and the authorized route for private files.
 */
final readonly class MediaController
{
    public const int MAX_FILES = 20;
    public const int PICKER_PER_PAGE = 24;

    public function __construct(
        private AdminPage $page,
        private MediaService $media,
        private MediaRepository $repository,
        private MediaAccess $access,
        private MediaPresenter $presenter,
        private MediaConfig $config,
        private MediaStorage $storage,
        private LanguageRepository $languages,
        private SiteContext $site,
        private TranslatorInterface $translator,
        private ResponseFactoryInterface $responses,
        private StreamFactoryInterface $streams,
    ) {}

    public function index(ServerRequestInterface $request): ResponseInterface
    {
        $filters = $this->filters($request);
        $query = $this->query($filters, 0, 1);
        $total = $this->repository->list($query)['total'];
        $pagination = $this->page->pagination($request, $total, $filters, 30);
        $result = $this->repository->list($this->query($filters, $pagination['offset'], $pagination['limit']));
        $locale = $this->page->locale($request);

        return $this->page->render($request, 'admin/media/index.html.twig', [
            'page_title' => 'media.title',
            'items' => array_map(fn(MediaItem $item): array => $this->presenter->present($item, $locale) + ['usage' => $item->usageCount], $result['items']),
            'filters' => $filters,
            'kinds' => $this->kindOptions($request),
            'folders' => $this->folderOptions($this->repository->folders(), true),
            'can_upload' => $this->access->can(MediaPermissions::UPLOAD),
            'can_folders' => $this->access->can(MediaPermissions::EDIT_ANY),
            'can_private' => $this->access->can(MediaPermissions::PRIVATE),
            'pagination' => $pagination,
        ]);
    }

    public function create(ServerRequestInterface $request): ResponseInterface
    {
        return $this->uploadPage($request, ['disk' => MediaStorage::PUBLIC, 'folder' => $this->page->query($request, 'folder')]);
    }

    public function store(ServerRequestInterface $request): ResponseInterface
    {
        $values = ['disk' => $this->page->input($request, 'disk'), 'folder' => $this->page->input($request, 'folder')];
        $files = self::uploadedFiles($request->getUploadedFiles()['files'] ?? []);
        if ($files === []) {
            return $this->uploadPage($request, $values, ['files' => 'validation.media.missing'], [], 422);
        }
        if (count($files) > self::MAX_FILES) {
            return $this->uploadPage($request, $values, ['files' => 'validation.media.too_many_files'], [], 422);
        }
        $stored = [];
        $failures = [];
        foreach ($files as $file) {
            $name = $file->getClientFilename() ?? '';
            $error = self::uploadError($file->getError());
            if ($error !== null) {
                $failures[] = ['name' => $name, 'error' => $error];

                continue;
            }
            $temporary = $this->storage->temporaryFile();
            try {
                $file->moveTo($temporary);
                $stored[] = $this->media->upload($temporary, $name, $values);
            } catch (ValidationException $e) {
                $failures[] = ['name' => $name, 'error' => $e->errors['file'] ?? (array_values($e->errors)[0] ?? 'validation.invalid')];
                if (isset($e->errors['disk']) || isset($e->errors['folder'])) {
                    return $this->uploadPage($request, $values, $e->errors, [], 422);
                }
            } catch (\RuntimeException $e) {
                if ($e instanceof AuthorizationException) {
                    throw $e;
                }
                @unlink($temporary);
                $failures[] = ['name' => $name, 'error' => 'validation.media.failed'];
            }
        }
        if ($stored !== []) {
            $this->page->flash($request, 'success', 'media.uploaded', ['count' => count($stored)]);
        }
        if ($failures !== []) {
            return $this->uploadPage($request, $values, ['files' => 'validation.media.some_failed'], $failures, 422);
        }

        return $this->page->redirect($request, count($stored) === 1 ? '/admin/media/' . $stored[0]->uuid : '/admin/media');
    }

    public function edit(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->item($request);

        return $this->editPage($request, $item, $this->values($item));
    }

    public function update(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->item($request);
        $values = ['texts' => $this->texts($request), 'folder' => $this->page->input($request, 'folder')];
        try {
            $item = $this->media->update($item->uuid, $values);
        } catch (ValidationException $e) {
            return $this->editPage($request, $item, $values, $e->errors, 422);
        }
        $this->page->flash($request, 'success', 'media.saved', ['name' => $item->originalName]);

        return $this->page->redirect($request, '/admin/media/' . $item->uuid);
    }

    public function delete(ServerRequestInterface $request): ResponseInterface
    {
        $item = $this->item($request);
        $back = '/admin/media/' . $item->uuid;
        if (($redirect = $this->page->requireSudo($request, $back)) !== null) {
            return $redirect;
        }
        try {
            $this->media->delete($item->uuid);
        } catch (ValidationException $e) {
            foreach ($e->errors as $error) {
                $this->page->flash($request, 'danger', $error);
            }

            return $this->page->redirect($request, $back);
        }
        $this->page->flash($request, 'success', 'media.deleted', ['name' => $item->originalName]);

        return $this->page->redirect($request, '/admin/media');
    }

    /**
     * Search results for the media field picker. A full page without
     * JavaScript; admin.js loads it into a dialog.
     */
    public function picker(ServerRequestInterface $request): ResponseInterface
    {
        $kind = $this->page->query($request, 'kind');
        $kinds = array_values(array_intersect(explode(',', $kind), FileType::KINDS));
        $search = $this->page->query($request, 'q');
        $filters = ['kind' => implode(',', $kinds), 'q' => $search, 'field' => $this->page->query($request, 'field')];
        $query = new MediaQuery(search: $search, kind: count($kinds) === 1 ? $kinds[0] : null, disk: MediaStorage::PUBLIC, limit: 1);
        $pagination = $this->page->pagination($request, $this->repository->list($query)['total'], $filters, self::PICKER_PER_PAGE);
        $items = $this->repository->list(new MediaQuery(search: $search, kind: $query->kind, disk: MediaStorage::PUBLIC, limit: $pagination['limit'], offset: $pagination['offset']))['items'];
        $locale = $this->page->locale($request);

        return $this->page->render($request, 'admin/media/picker.html.twig', [
            'page_title' => 'media.picker.title',
            'items' => array_map(fn(MediaItem $item): array => $this->presenter->present($item, $locale), $items),
            'filters' => $filters,
            'pagination' => $pagination,
        ]);
    }

    /**
     * Streams a file through the authorization check (`media.private`). Private
     * files are never reachable any other way.
     */
    public function file(ServerRequestInterface $request): ResponseInterface
    {
        $variant = $this->page->parameter($request, 'variant');
        try {
            $file = $this->media->file($this->page->parameter($request, 'uuid'), $variant === '' ? null : $variant);
        } catch (ValidationException) {
            throw new NotFoundHttpException();
        }
        $handle = @fopen($file['path'], 'rb');
        if ($handle === false) {
            throw new NotFoundHttpException();
        }
        $ascii = (string) preg_replace('/[^A-Za-z0-9._-]+/', '_', $file['name']);
        $disposition = ($file['inline'] ? 'inline' : 'attachment') . '; filename="' . ($ascii === '' ? 'file' : $ascii) . "\"; filename*=UTF-8''" . rawurlencode($file['name']);

        return $this->responses->createResponse(200)
            ->withHeader('Content-Type', $file['mime'])
            ->withHeader('Content-Length', (string) filesize($file['path']))
            ->withHeader('Content-Disposition', $disposition)
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Cache-Control', 'private, no-store')
            ->withHeader('Content-Security-Policy', "default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox")
            ->withHeader('Cross-Origin-Resource-Policy', 'same-origin')
            ->withBody($this->streams->createStreamFromResource($handle));
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     * @param list<array{name: string, error: string}> $failures
     */
    private function uploadPage(ServerRequestInterface $request, array $values, array $errors = [], array $failures = [], int $status = 200): ResponseInterface
    {
        $this->access->can(MediaPermissions::UPLOAD) || throw new AuthorizationException(MediaPermissions::UPLOAD);
        $locale = $this->page->locale($request);
        $disks = [['value' => MediaStorage::PUBLIC, 'label' => $this->t($locale, 'media.disk.public')]];
        if ($this->access->can(MediaPermissions::PRIVATE)) {
            $disks[] = ['value' => MediaStorage::PRIVATE, 'label' => $this->t($locale, 'media.disk.private')];
        }

        return $this->page->render($request, 'admin/media/upload.html.twig', [
            'page_title' => 'media.upload',
            'values' => $values,
            'errors' => $errors,
            'failures' => $failures,
            'disks' => $disks,
            'folders' => $this->folderOptions($this->repository->folders(), false),
            'accept' => $this->config->accept(),
            'extensions' => implode(', ', array_keys($this->config->types)),
            'max_size' => $this->config->maxUploadBytes,
            'max_files' => self::MAX_FILES,
            'breadcrumbs' => [
                ['label' => $this->t($locale, 'media.title'), 'path' => '/admin/media'],
                ['label' => $this->t($locale, 'media.upload'), 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @param array{texts: array<string, array<string, string>>, folder: string} $values
     * @param array<string, string> $errors
     */
    private function editPage(ServerRequestInterface $request, MediaItem $item, array $values, array $errors = [], int $status = 200): ResponseInterface
    {
        $locale = $this->page->locale($request);
        $languages = [];
        foreach ($this->site->languages as $code) {
            $language = $this->languages->find($code);
            $languages[] = ['code' => $code, 'name' => $language->nativeName ?? $code, 'dir' => $language->direction ?? 'ltr'];
        }
        $usage = $this->repository->contentUsage($item->id);
        $folder = $item->folderId === null ? null : $this->repository->findFolderById($item->folderId);
        $labels = [];
        foreach ($this->site->languages as $code) {
            foreach (['title', 'alt', 'caption'] as $key) {
                $labels['texts.' . $code . '.' . $key] = 'media.field.' . $key;
            }
        }

        return $this->page->render($request, 'admin/media/edit.html.twig', [
            'heading' => $item->title($locale, $this->site->defaultLanguage),
            'item' => $item,
            'media' => $this->presenter->present($item, $locale),
            'variants' => array_map(fn($v): array => ['name' => $v->name, 'width' => $v->width, 'height' => $v->height, 'size' => $v->size, 'url' => $this->presenter->url($item, $v)], array_values($item->variants)),
            'folder' => $folder,
            'values' => $values,
            'errors' => $errors,
            'error_labels' => $labels + ['folder' => 'media.field.folder'],
            'languages' => $languages,
            'folders' => $this->folderOptions($this->repository->folders(), false),
            'usage' => $usage,
            'can_edit' => $this->access->canEdit($item),
            'can_delete' => $this->access->canDelete($item) && $usage === [],
            'breadcrumbs' => [
                ['label' => $this->t($locale, 'media.title'), 'path' => '/admin/media'],
                ['label' => $item->originalName, 'path' => ''],
            ],
        ], $status);
    }

    /**
     * @return array{texts: array<string, array<string, string>>, folder: string}
     */
    private function values(MediaItem $item): array
    {
        $texts = [];
        foreach ($this->site->languages as $code) {
            $text = $item->texts[$code] ?? null;
            $texts[$code] = ['title' => $text->title ?? '', 'alt' => $text->alt ?? '', 'caption' => $text->caption ?? ''];
        }
        $folder = $item->folderId === null ? null : $this->repository->findFolderById($item->folderId);

        return ['texts' => $texts, 'folder' => $folder->uuid ?? ''];
    }

    /**
     * @return array<string, array<string, string>>
     */
    private function texts(ServerRequestInterface $request): array
    {
        $body = $request->getParsedBody();
        $raw = is_array($body) && is_array($body['texts'] ?? null) ? $body['texts'] : [];
        $texts = [];
        foreach ($this->site->languages as $code) {
            $values = is_array($raw[$code] ?? null) ? $raw[$code] : [];
            foreach (['title', 'alt', 'caption'] as $key) {
                $texts[$code][$key] = is_string($values[$key] ?? null) ? $values[$key] : '';
            }
        }

        return $texts;
    }

    /**
     * @return array{q: string, kind: string, folder: string, disk: string, missing_alt: string}
     */
    private function filters(ServerRequestInterface $request): array
    {
        $kind = $this->page->query($request, 'kind');
        $disk = $this->page->query($request, 'disk');
        $folder = $this->page->query($request, 'folder');

        return [
            'q' => $this->page->query($request, 'q'),
            'kind' => in_array($kind, FileType::KINDS, true) ? $kind : '',
            'folder' => $folder === MediaQuery::NO_FOLDER || $this->repository->findFolder($folder) !== null ? $folder : '',
            'disk' => in_array($disk, MediaStorage::DISKS, true) ? $disk : '',
            'missing_alt' => $this->page->query($request, 'missing_alt') === '1' ? '1' : '',
        ];
    }

    /**
     * @param array{q: string, kind: string, folder: string, disk: string, missing_alt: string} $filters
     */
    private function query(array $filters, int $offset, int $limit): MediaQuery
    {
        $folder = match ($filters['folder']) {
            '' => null,
            MediaQuery::NO_FOLDER => MediaQuery::NO_FOLDER,
            default => $this->repository->findFolder($filters['folder'])?->id,
        };

        return new MediaQuery(
            search: $filters['q'],
            kind: $filters['kind'] === '' ? null : $filters['kind'],
            folder: $folder,
            // Without media.private the list shows public items only.
            disk: $filters['disk'] !== '' ? $filters['disk'] : ($this->access->can(MediaPermissions::PRIVATE) ? null : MediaStorage::PUBLIC),
            missingAlt: $filters['missing_alt'] === '1',
            limit: $limit,
            offset: $offset,
        );
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function kindOptions(ServerRequestInterface $request): array
    {
        $locale = $this->page->locale($request);
        $options = [['value' => '', 'label' => $this->t($locale, 'media.kind.all')]];
        foreach (FileType::KINDS as $kind) {
            $options[] = ['value' => $kind, 'label' => $this->t($locale, 'media.kind.' . $kind)];
        }

        return $options;
    }

    /**
     * @param list<MediaFolder> $folders tree-ordered
     *
     * @return list<array{value: string, label: string}>
     */
    private function folderOptions(array $folders, bool $filter): array
    {
        $options = [];
        foreach ($folders as $folder) {
            $options[] = ['value' => $folder->uuid, 'label' => str_repeat('— ', $folder->depth) . $folder->name];
        }

        return $options;
    }

    private function item(ServerRequestInterface $request): MediaItem
    {
        $item = $this->repository->find($this->page->parameter($request, 'uuid')) ?? throw new NotFoundHttpException();
        if (!$this->access->canSee($item)) {
            throw new AuthorizationException(MediaPermissions::PRIVATE);
        }

        return $item;
    }

    /**
     * @return list<UploadedFileInterface>
     */
    private static function uploadedFiles(mixed $files): array
    {
        if ($files instanceof UploadedFileInterface) {
            $files = [$files];
        }
        if (!is_array($files)) {
            return [];
        }

        return array_values(array_filter($files, static fn(mixed $f): bool => $f instanceof UploadedFileInterface && $f->getError() !== UPLOAD_ERR_NO_FILE));
    }

    private static function uploadError(int $code): ?string
    {
        return match ($code) {
            UPLOAD_ERR_OK => null,
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'validation.media.too_large',
            UPLOAD_ERR_PARTIAL => 'validation.media.partial',
            default => 'validation.media.failed',
        };
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function t(string $locale, string $key, array $parameters = []): string
    {
        return $this->translator->translate($key, $parameters, $locale);
    }
}
